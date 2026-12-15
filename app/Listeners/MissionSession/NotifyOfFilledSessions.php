<?php

namespace App\Listeners\MissionSession;

use App\Enums\PRFAppTopics;
use App\Enums\PRFResponsibleDesk;
use App\Events\MissionSession\SessionsFilledByAI;
use App\Helpers\Utils;
use App\Models\Member;
use App\Notifications\MissionSession\SessionsFilledByAINotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Notification;

/**
 * The approved team in the Missions app, and the rest of the mission desk in Leadership.
 */
class NotifyOfFilledSessions implements ShouldQueue
{
    public string $queue = 'high';

    public function handle(SessionsFilledByAI $event): void
    {
        $mission = $event->mission;
        $team = $mission->approvedSubscriptions()->with('member')->get()->pluck('member')->filter()->unique('id');

        Notification::send($team, new SessionsFilledByAINotification($mission));

        // Plain mail routes for the desk are left out: this notice is not sent by mail.
        $desk = Utils::deskRecipients(PRFResponsibleDesk::MISSIONS_DESK)->filter(
            fn(object $recipient) => $recipient instanceof Member && !$team->contains('id', $recipient->id),
        );

        Notification::send($desk, new SessionsFilledByAINotification($mission, PRFAppTopics::LEADERSHIP_APP));
    }
}
