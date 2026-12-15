<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Makes API writes safe to repeat. A POST, PUT, PATCH or DELETE carrying an `Idempotency-Key`
 * header runs once per tenant, user and key: the first 2xx or 4xx response is stored and a repeat
 * gets it back with `Idempotent-Replayed: true`. Responses built from an exception, and the statuses
 * in NOT_STORED, are not stored. The row is inserted before the handler runs, so of two simultaneous
 * requests only one runs it; the other gets 409.
 *
 * It must come after `tenant.initialized`, `auth:sanctum` and `tenant.validate`, so a signed-out
 * caller or one outside the tenant never reaches a stored response. Route permission middleware and
 * a FormRequest's `authorize()` run after this middleware, so a replay skips them: the only thing it
 * can return is the caller's own earlier response.
 */
class IdempotentRequests
{
    public const MAX_KEY_LENGTH = 64;

    /** Seconds after which a request that never finished is treated as abandoned. */
    public const LOCK_SECONDS = 300;

    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** Statuses that describe the moment or the caller's access, not the request, so a retry runs again. */
    private const NOT_STORED = [401, 403, 408, 409, 425, 429];

    public function handle(Request $request, Closure $next): Response
    {
        $header = $request->header('Idempotency-Key');
        $user = $request->user();

        if ($header === null || $user === null || !in_array($request->getMethod(), self::WRITE_METHODS, true)) {
            return $next($request);
        }

        $key = trim($header);

        if ($key === '' || mb_strlen($key) > self::MAX_KEY_LENGTH) {
            return $this->error(422, 'idempotency_key_invalid', 'The idempotency key must be 1 to 64 characters.');
        }

        $userId = (int) $user->getAuthIdentifier();

        $claimId = $this->claim($request, $userId, $key);

        if ($claimId === null) {
            return $this->answerRepeat($request, $userId, $key);
        }

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->claimed($claimId)->delete();

            throw $exception;
        }

        // The handler has committed: failing to keep its response must not turn it into an error.
        try {
            $this->settle($claimId, $response);
        } catch (Throwable $exception) {
            report($exception);
        }

        return $response;
    }

    /**
     * Reserves the key through the unique index and returns the id of the new row. Null when another
     * request holds the key or has used it.
     */
    private function claim(Request $request, int $userId, string $key): ?int
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $now = now();

            // A query-level insert skips model events, so the tenant is set here.
            $inserted = IdempotencyKey::query()
                ->toBase()
                ->insertOrIgnoreReturning(
                    [
                        'tenant_id' => tenant('id'),
                        'user_id' => $userId,
                        'key' => $key,
                        'method' => $request->getMethod(),
                        'path' => $request->path(),
                        'locked_until' => $now->copy()->addSeconds(self::LOCK_SECONDS),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    ['id'],
                    ['tenant_id', 'user_id', 'key'],
                )
                ->first();

            if ($inserted !== null) {
                return (int) $inserted->id;
            }

            if ($this->clearStale($userId, $key) === 0) {
                return null;
            }
        }

        return null;
    }

    /**
     * Removes a row whose retention has passed, or whose request died, so the key can be used again.
     */
    private function clearStale(int $userId, string $key): int
    {
        return $this
            ->scope($userId, $key)
            ->where(function (Builder $query): void {
                $query
                    ->where('created_at', '<', now()->subDays(IdempotencyKey::RETENTION_DAYS))
                    ->orWhere(function (Builder $abandoned): void {
                        $abandoned->whereNull('status')->where('locked_until', '<', now());
                    });
            })
            ->delete();
    }

    private function answerRepeat(Request $request, int $userId, string $key): Response
    {
        $row = $this->scope($userId, $key)->first();

        if ($row !== null && ($row->method !== $request->getMethod() || $row->path !== $request->path())) {
            return $this->error(422, 'idempotency_key_reused', 'This idempotency key was used for another request.');
        }

        // No row means the first request freed the key just now: the client retries either way.
        if ($row === null || $row->status === null) {
            return $this->error(
                409,
                'idempotency_key_in_progress',
                'A request with this idempotency key is still running.',
                ['Retry-After' => '1'],
            );
        }

        $response = $row->response === null
            ? new \Illuminate\Http\Response('', $row->status)
            : new JsonResponse($row->response, $row->status, [], 0, true);
        $response->headers->set('Idempotent-Replayed', 'true');

        return $response;
    }

    /**
     * Stores the response when a repeat should receive it; otherwise frees the key. Responses built
     * from an exception (validation, authorization, not found) are not stored, so the corrected
     * request can reuse the key.
     */
    private function settle(int $claimId, Response $response): void
    {
        $status = $response->getStatusCode();
        // Streamed and file responses have no content to keep (false).
        $content = $response->getContent();

        $storable =
            $content !== false
            && ($response->exception ?? null) === null
            && $status >= 200
            && $status < 500
            && !in_array($status, self::NOT_STORED, true)
            && ($content === '' || $response instanceof JsonResponse);

        if (!$storable) {
            $this->claimed($claimId)->delete();

            return;
        }

        $this->claimed($claimId)->update([
            'status' => $status,
            'response' => $content === '' ? null : $content,
            'locked_until' => null,
        ]);
    }

    /**
     * @return Builder<IdempotencyKey>
     */
    private function scope(int $userId, string $key): Builder
    {
        return IdempotencyKey::query()->where('user_id', $userId)->where('key', $key);
    }

    /**
     * The row this request claimed. A request that outlives the lock may find it replaced by a newer
     * claim, which has another id and is left alone.
     *
     * @return Builder<IdempotencyKey>
     */
    private function claimed(int $claimId): Builder
    {
        return IdempotencyKey::query()->whereKey($claimId)->whereNull('status');
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function error(int $status, string $code, string $message, array $headers = []): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], $status, $headers);
    }
}
