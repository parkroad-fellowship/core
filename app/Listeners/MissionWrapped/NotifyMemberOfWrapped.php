<?php

namespace App\Listeners\MissionWrapped;

use App\Events\MissionWrapped\MissionWrappedCompleted;
use App\Notifications\MissionWrapped\MissionWrappedReadyNotification;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Notification;

class NotifyMemberOfWrapped implements ShouldQueue, ShouldHandleEventsAfterCommit
{
    /** A Wrapped that has been removed for good has nothing to announce. */
    public bool $deleteWhenMissingModels = true;

    public function viaQueue(): string
    {
        return 'high';
    }

    public function handle(MissionWrappedCompleted $event): void
    {
        $wrapped = $event->wrapped;
        $member = $wrapped->member;

        // Either can be deleted while the Wrapped is being generated.
        if ($wrapped->trashed() || $member === null) {
            return;
        }

        Notification::send($member, new MissionWrappedReadyNotification($wrapped));
    }
}
