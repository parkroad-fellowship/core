<?php

namespace App\Jobs\Notification;

use App\Helpers\NotificationInbox;
use App\Models\User;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Str;

class MarkReadJob
{
    use Dispatchable;

    public function __construct(
        public string $id,
        public User $user,
    ) {}

    public function handle(): void
    {
        abort_unless(Str::isUuid($this->id), 404);

        NotificationInbox::for($this->user)->whereKey($this->id)->firstOrFail()->markAsRead();
    }
}
