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
 * gets it back with `Idempotent-Replayed: true`. The row is inserted before the handler runs, so of
 * two simultaneous requests only one runs it; the other gets 409.
 *
 * It must come after `tenant.initialized`, `auth:sanctum` and `tenant.validate`, so a caller who may
 * no longer make the request never reaches a stored response.
 */
class IdempotentRequests
{
    public const MAX_KEY_LENGTH = 64;

    /** Seconds after which a request that never finished is treated as abandoned. */
    public const LOCK_SECONDS = 300;

    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** Statuses that describe the moment, not the request, so a retry is free to run again. */
    private const NOT_STORED = [408, 409, 425, 429];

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

        if (!$this->claim($request, $userId, $key)) {
            return $this->answerRepeat($request, $userId, $key);
        }

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->running($userId, $key)->delete();

            throw $exception;
        }

        $this->settle($userId, $key, $response);

        return $response;
    }

    /**
     * Reserves the key through the unique index. False when another request holds it or has used it.
     */
    private function claim(Request $request, int $userId, string $key): bool
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $now = now();

            // A query-level insert skips model events, so the tenant is set here.
            $inserted = IdempotencyKey::query()->insertOrIgnore([
                'tenant_id' => tenant('id'),
                'user_id' => $userId,
                'key' => $key,
                'method' => $request->getMethod(),
                'path' => $request->path(),
                'locked_until' => $now->copy()->addSeconds(self::LOCK_SECONDS),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted === 1) {
                return true;
            }

            if ($this->clearStale($userId, $key) === 0) {
                return false;
            }
        }

        return false;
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
    private function settle(int $userId, string $key, Response $response): void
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
            $this->running($userId, $key)->delete();

            return;
        }

        $this->running($userId, $key)->update([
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
     * @return Builder<IdempotencyKey>
     */
    private function running(int $userId, string $key): Builder
    {
        return $this->scope($userId, $key)->whereNull('status');
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function error(int $status, string $code, string $message, array $headers = []): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], $status, $headers);
    }
}
