<?php

namespace App\Jobs\Auth;

use App\Enums\PRFAppTopics;
use App\Models\Member;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Bus\Dispatchable;
use Laravel\Sanctum\PersonalAccessToken;

class LogoutJob
{
    use Dispatchable;

    public function __construct(
        public User $user,
        public ?string $fcmToken = null,
        public ?PRFAppTopics $app = null,
    ) {}

    /**
     * Ends this phone's session: its access token and, when given, its push token.
     */
    public function handle(): void
    {
        $accessToken = $this->user->currentAccessToken();

        // A cookie session carries a transient token, which has nothing to delete.
        if ($accessToken instanceof PersonalAccessToken) {
            $accessToken->delete();
        }

        if (!$this->fcmToken) {
            return;
        }

        // Registration merges tokens under the same lock, so neither can write back a stale list.
        $this->user
            ->getConnection()
            ->transaction(function (): void {
                $user = User::query()->lockForUpdate()->findOrFail($this->user->id);

                $owners = [
                    $user,
                    Member::query()->where('user_id', $user->id)->first(),
                    Student::query()->where('user_id', $user->id)->first(),
                ];

                foreach (array_filter($owners) as $owner) {
                    $current = (array) $owner->fcm_tokens;
                    $remaining = $this->without($current);

                    if (count($remaining) !== count($current)) {
                        $owner->update(['fcm_tokens' => $remaining]);
                    }
                }
            });
    }

    /**
     * The same push token may be registered for another app on this phone, so an entry
     * that names a different app is kept. Without a known app, only entries saved without
     * one are removed.
     *
     * @param  array<int, mixed>  $tokens
     * @return list<mixed>
     */
    private function without(array $tokens): array
    {
        return collect($tokens)
            ->reject(fn($entry) => is_array($entry)
                ? ($entry['token'] ?? null) === $this->fcmToken
                    && (($entry['app'] ?? null) === null || $entry['app'] === $this->app?->value)
                : $entry === $this->fcmToken)
            ->values()
            ->all();
    }
}
