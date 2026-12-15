<?php

namespace App\Listeners\MissionSubscription;

use App\Events\MissionSubscription\MissionSubscriptionExempted;
use App\Notifications\MissionSubscription\SubscriptionExemptedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

class NotifyMemberOfExemption implements ShouldQueue
{
    public string $queue = 'high';

    public function handle(MissionSubscriptionExempted $event): void
    {
        $event->missionSubscription->member?->notify(new SubscriptionExemptedNotification($event->missionSubscription));
    }
}
