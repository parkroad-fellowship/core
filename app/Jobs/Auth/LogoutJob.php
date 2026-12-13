<?php

namespace App\Jobs\Auth;

use App\Enums\PRFAppTopics;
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

        RemovePushTokenJob::dispatchSync($this->user, $this->fcmToken, $this->app);
    }
}
