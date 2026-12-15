<?php

namespace App\Listeners\MissionSubscription;

use App\Enums\PRFResponsibleDesk;
use App\Events\MissionSubscription\HeldApplicationCleared;
use App\Helpers\Utils;
use App\Notifications\MissionSubscription\HeldApplicationClearedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Notification;

class NotifyMissionDeskOfClearedApplication implements ShouldQueue
{
    public string $queue = 'high';

    public function handle(HeldApplicationCleared $event): void
    {
        Notification::send(
            Utils::deskRecipients(PRFResponsibleDesk::MISSIONS_DESK),
            new HeldApplicationClearedNotification($event->missionSubscription),
        );
    }
}
