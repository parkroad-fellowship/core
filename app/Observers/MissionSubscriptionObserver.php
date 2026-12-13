<?php

namespace App\Observers;

use App\Enums\PRFMissionSubscriptionStatus;
use App\Events\MissionSubscription\MissionSubscriptionCreated;
use App\Events\MissionSubscription\MissionSubscriptionStatusChanged;
use App\Models\MissionSubscription;
use App\Services\Missions\CourseworkCheck;

/**
 * Translates MissionSubscription lifecycle changes into domain events; side effects live in listeners.
 */
class MissionSubscriptionObserver
{
    /**
     * The coursework hold. It sits here so that no way of approving (API, panel, job) can skip it.
     */
    public function saving(MissionSubscription $missionSubscription): void
    {
        if (
            $missionSubscription->status === PRFMissionSubscriptionStatus::APPROVED
            && $missionSubscription->isDirty(['status', 'mission_id', 'member_id'])
        ) {
            app(CourseworkCheck::class)->ensureCanApprove($missionSubscription);
        }
    }

    public function created(MissionSubscription $missionSubscription): void
    {
        MissionSubscriptionCreated::dispatch($missionSubscription);
    }

    public function updated(MissionSubscription $missionSubscription): void
    {
        if ($missionSubscription->wasChanged('status')) {
            MissionSubscriptionStatusChanged::dispatch($missionSubscription);
        }
    }
}
