<?php

namespace App\Http\Controllers\API;

use App\Enums\PRFAppTopics;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\LogoutRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\SocialAuthRequest;
use App\Http\Requests\User\UpdateRequest;
use App\Http\Resources\User\Resource;
use App\Jobs\Auth\DeleteStudentProfileJob;
use App\Jobs\Auth\LoginSocialLeaderJob;
use App\Jobs\Auth\LoginSocialUserJob;
use App\Jobs\Auth\LoginUserJob;
use App\Jobs\Auth\LogoutJob;
use App\Jobs\Auth\RegisterJob;
use App\Jobs\Auth\RegisterStudentJob;
use App\Models\APIClient;
use App\Models\Member;
use App\Models\Student;
use App\Models\User;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\NewAccessToken;
use Spatie\QueryBuilder\QueryBuilder;
use Throwable;

class AuthController extends Controller
{
    /**
     * Handle the login request.
     *
     * @param  LoginRequest  $request  The login request.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $user = LoginUserJob::dispatchSync($validated);

            if (!$user->belongsToTenant(tenant('id'))) {
                return response()->json([
                    'message' => 'User is not a member of this fellowship.',
                    'code' => 'TENANT_USER_MISMATCH',
                ], 403);
            }

            $apiClient = $this->resolveAPIClient($request);

            if ($apiClient && !$apiClient->allowsUser($user)) {
                return response()->json([
                    'message' => 'You are not authorized to access this application.',
                ], 403);
            }

            return response()->json([
                'token' => $this->createTokenForClient($user, $apiClient, $validated['device_id'])->plainTextToken,
            ]);
        } catch (Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], 422);
        }
    }

    /**
     * Retrieve the authenticated user.
     */
    public function me(): Resource
    {
        $user = QueryBuilder::for(User::class)
            ->where('id', Auth::id())
            ->allowedIncludes(...User::INCLUDES)
            ->firstOrFail();

        return new Resource($user);
    }

    public function register(RegisterRequest $request): Resource|JsonResponse
    {
        $validated = $request->validated();

        try {
            $user = RegisterJob::dispatchSync($validated);

            $user->load(['roles.permissions']);

            return new Resource($user);
        } catch (Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], 422);
        }
    }

    /**
     * Sign out the phone making the request. Other phones on the same account stay signed in.
     */
    public function logout(LogoutRequest $request): JsonResponse
    {
        LogoutJob::dispatchSync(
            $request->user(),
            $request->validated('fcm_token'),
            PRFAppTopics::fromAppHeader($request->header('X-PRF-App', '')),
        );

        return response()->json([
            'message' => 'Logged out',
        ]);
    }

    public function registerStudent(Request $request): \App\Http\Resources\StudentUser\Resource
    {
        $results = RegisterStudentJob::dispatchSync();

        $user = $results[0];
        $password = $results[1];

        $user->load(['roles.permissions', 'student']);
        $apiClient = $this->resolveAPIClient($request);

        return new \App\Http\Resources\StudentUser\Resource($user)->additional([
            'token' => $this->createTokenForClient($user, $apiClient)->plainTextToken,
            'password' => $password,
        ]);
    }

    public function socialLogin(SocialAuthRequest $request): JsonResponse
    {
        $validated = $request->validated();
        try {
            $user = LoginSocialUserJob::dispatchSync($validated);
            $apiClient = $this->resolveAPIClient($request);

            if ($apiClient && !$apiClient->allowsUser($user)) {
                return response()->json([
                    'message' => 'You are not authorized to access this application.',
                ], 403);
            }

            return response()->json([
                'token' => $this->createTokenForClient($user, $apiClient, $validated['device_id'])->plainTextToken,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function updateProfile(UpdateRequest $request): Resource
    {
        $validated = $request->validated();

        // Push tokens are read, merged and written under the user's row lock, as sign-out removes them.
        $user = new User()
            ->getConnection()
            ->transaction(function () use ($request, $validated): User {
                $user = User::query()->lockForUpdate()->findOrFail(Auth::id());

                $data = [];

                if (Arr::has($validated, 'timezone')) {
                    $data['timezone'] = $validated['timezone'];
                }

                if (Arr::has($validated, 'mission_reminders')) {
                    $data['mission_reminders'] = $validated['mission_reminders'];
                }

                if (Arr::has($validated, 'fcm_tokens')) {
                    $data['fcm_tokens'] = $this->mergePushTokens($user, $request, (array) $validated['fcm_tokens']);
                }

                $user->update($data);

                // Update the members table with tokens if available
                $member = Member::where('user_id', $user->id)->first();
                if ($member && isset($data['fcm_tokens'])) {
                    $member->update([
                        'fcm_tokens' => $data['fcm_tokens'],
                    ]);
                }

                return $user;
            });

        $user->refresh();

        return new Resource($user);
    }

    public function updateStudentProfile(UpdateRequest $request): \App\Http\Resources\StudentUser\Resource
    {
        $validated = $request->validated();

        // Push tokens are read, merged and written under the user's row lock, as sign-out removes them.
        $user = new User()
            ->getConnection()
            ->transaction(function () use ($request, $validated): User {
                $user = User::query()->lockForUpdate()->findOrFail(Auth::id());

                $data = [];

                if (Arr::has($validated, 'fcm_tokens')) {
                    $data['fcm_tokens'] = $this->mergePushTokens($user, $request, (array) $validated['fcm_tokens']);
                }

                $user->update($data);

                // Update the students table with tokens if available
                Student::where('user_id', $user->id)->update([
                    'fcm_tokens' => $user->fcm_tokens,
                ]);

                return $user;
            });

        $user->refresh();
        $user->load(['roles.permissions', 'student']);

        return new \App\Http\Resources\StudentUser\Resource($user);
    }

    /**
     * Replaces entries with the same token AND the same app, then adds the new ones. The same token
     * may exist for different apps (same device, shared Firebase project).
     *
     * @param  array<mixed>  $newTokenValues
     * @return array<int, mixed>
     */
    private function mergePushTokens(User $user, Request $request, array $newTokenValues): array
    {
        $appTopic = PRFAppTopics::fromAppHeader($request->header('X-PRF-App', ''));

        return collect((array) $user->fcm_tokens)
            ->reject(fn($t) => is_array($t)
                ? in_array($t['token'], $newTokenValues) && $t['app'] === $appTopic?->value
                : in_array($t, $newTokenValues))
            ->merge(collect($newTokenValues)->map(fn($token) => [
                'token' => $token,
                'app' => $appTopic?->value,
            ]))
            ->values()
            ->all();
    }

    public function deleteStudentProfile(): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();

        DeleteStudentProfileJob::dispatchSync($user);

        return response()->json([
            'message' => 'Your profile has been deleted successfully',
        ], 204);
    }

    public function socialLeaderLogin(SocialAuthRequest $request): JsonResponse
    {
        $validated = $request->validated();
        try {
            $user = LoginSocialLeaderJob::dispatchSync($validated);
            $apiClient = $this->resolveAPIClient($request);

            if ($apiClient && !$apiClient->allowsUser($user)) {
                return response()->json([
                    'message' => 'You are not authorized to access this application.',
                ], 403);
            }

            return response()->json([
                'token' => $this->createTokenForClient($user, $apiClient, $validated['device_id'])->plainTextToken,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function resolveAPIClient(Request $request): ?APIClient
    {
        $appId = $request->header('X-PRF-App-ID');

        if (!$appId) {
            return null;
        }

        return APIClient::query()->active()->where('app_id', $appId)->first();
    }

    private function createTokenForClient(User $user, ?APIClient $apiClient, ?string $deviceId = null): NewAccessToken
    {
        // Each part keeps its place and is encoded, so no ':' inside an app or device id can make two
        // different phones share a name.
        $tokenName = 'auth_token:' . rawurlencode($apiClient->app_id ?? '') . ':' . rawurlencode($deviceId ?? '');

        $names = [$tokenName];
        $parts = array_filter([$apiClient->app_id ?? null, $deviceId], fn(?string $part): bool => filled($part));

        // Sessions from before names were encoded joined only the filled parts, unencoded. That name is
        // replaced too, unless a ':' or '%' in a part means it could belong to another phone.
        if (filled($deviceId) && array_all($parts, fn(string $part): bool => rawurlencode($part) === $part)) {
            $names[] = implode(':', ['auth_token', ...$parts]);
        }

        // One session per app per phone: only this phone's earlier token is replaced
        // A token issued to another client is left alone; older ones recorded none.
        $user
            ->tokens()
            ->whereIn('name', $names)
            ->where(fn($tokens) => $tokens->whereNull('api_client_id')->orWhere('api_client_id', $apiClient?->id))
            ->delete();

        $token = $user->createToken($tokenName);

        // Store the api_client_id on the token for later verification
        if ($apiClient) {
            // Forced: Sanctum's model does not list the column as fillable.
            $token->accessToken->forceFill(['api_client_id' => $apiClient->id])->save();
        }

        return $token;
    }
}
