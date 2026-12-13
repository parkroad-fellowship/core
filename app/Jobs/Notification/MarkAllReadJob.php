<?php

namespace App\Jobs\Notification;

use App\Helpers\NotificationInbox;
use App\Models\User;
use Illuminate\Foundation\Bus\Dispatchable;

class MarkAllReadJob
{
    use Dispatchable;

    public function __construct(
        public User $user,
    ) {}

    public function handle(): void
    {
        NotificationInbox::for($this->user)->unread()->get()->markAsRead();
    }
}
