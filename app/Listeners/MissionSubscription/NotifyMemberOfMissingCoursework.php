<?php

namespace App\Listeners\MissionSubscription;

use App\Enums\PRFMissionSubscriptionStatus;
use App\Events\MissionSubscription\MissionSubscriptionCreated;
use App\Notifications\MissionSubscription\CourseworkMissingNotification;
use App\Services\Missions\CourseworkCheck;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Told on applying whether or not the hold is on; applying is never blocked.
 */
class NotifyMemberOfMissingCoursework implements ShouldQueue
{
    public string $queue = 'high';

    public function handle(MissionSubscriptionCreated $event): void
    {
        $subscription = $event->missionSubscription;

        if (
            $subscription->exempted_at !== null
            || in_array(
                $subscription->status,
                [
                    PRFMissionSubscriptionStatus::APPROVED,
                    PRFMissionSubscriptionStatus::WITHDRAWN,
                ],
                true,
            )
        ) {
            return;
        }

        $missing = app(CourseworkCheck::class)->missingFor($subscription);

        if ($missing->isNotEmpty()) {
            $subscription->member?->notify(
                new CourseworkMissingNotification($subscription, $missing->pluck('name')->values()->all()),
            );
        }
    }
}
