<?php

namespace App\Listeners\MissionSubscription;

use App\Events\MissionSubscription\MissionSubscriptionCreated;
use App\Jobs\MissionSubscription\IdentifyConflictJob;
use App\Jobs\MissionSubscription\NotifyMemberJob;
use Illuminate\Support\Facades\Bus;

/**
 * Looks for a clash, then tells the member where the application stands. Chained, so that a second
 * worker cannot send the notice before the check has run.
 */
class IdentifySubscriptionConflicts
{
    public function handle(MissionSubscriptionCreated $event): void
    {
        Bus::chain([
            new IdentifyConflictJob($event->missionSubscription),
            new NotifyMemberJob($event->missionSubscription),
        ])->dispatch();
    }
}
