<?php

namespace App\Listeners\MissionSession;

use App\Events\MissionSession\MissionSessionAdded;
use App\Models\Member;
use App\Notifications\MissionSession\MissionSessionAddedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Notification;

/**
 * The approved team, without whoever added the session.
 */
class NotifyTeamOfNewSession implements ShouldQueue
{
    public string $queue = 'high';

    public function handle(MissionSessionAdded $event): void
    {
        $team = $event
            ->missionSession
            ->mission
            ->approvedSubscriptions()
            ->with('member')
            ->get()
            ->pluck('member')
            ->filter()
            ->unique('id')
            ->reject(
                fn(Member $member) => $event->addedByUserId !== null && $member->user_id === $event->addedByUserId,
            );

        Notification::send($team, new MissionSessionAddedNotification($event->missionSession));
    }
}
