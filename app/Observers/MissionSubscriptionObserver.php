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
        // An exemption ends with the application it was given to: withdrawing clears it, and a
        // withdrawn application coming back does not bring one with it.
        if (
            $missionSubscription->isDirty('status')
            && in_array(
                PRFMissionSubscriptionStatus::WITHDRAWN,
                [$missionSubscription->status, $missionSubscription->getOriginal('status')],
                true,
            )
        ) {
            $this->clearExemption($missionSubscription);
        }

        // Nor does it pass to another member or mission put on the same row, unless this save grants it.
        if (
            $missionSubscription->exists
            && $missionSubscription->isDirty(['member_id', 'mission_id'])
            && !$missionSubscription->isDirty('exempted_at')
        ) {
            $this->clearExemption($missionSubscription);
        }

        if (
            $missionSubscription->status === PRFMissionSubscriptionStatus::APPROVED
            && $missionSubscription->isDirty(['status', 'mission_id', 'member_id'])
        ) {
            app(CourseworkCheck::class)->ensureCanApprove($missionSubscription);
        }
    }

    /**
     * A removed application comes back as a new one: pending, with no exemption.
     */
    public function restoring(MissionSubscription $missionSubscription): void
    {
        // restore() fires this for a row that was never removed, too.
        if (!$missionSubscription->trashed()) {
            return;
        }

        $this->clearExemption($missionSubscription);
        $missionSubscription->status = PRFMissionSubscriptionStatus::PENDING;
    }

    public function created(MissionSubscription $missionSubscription): void
    {
        MissionSubscriptionCreated::dispatch($missionSubscription);
    }

    public function updated(MissionSubscription $missionSubscription): void
    {
        if ($missionSubscription->wasChanged('status') && !$missionSubscription->statusReportedAsNew) {
            MissionSubscriptionStatusChanged::dispatch($missionSubscription);
        }
    }

    private function clearExemption(MissionSubscription $missionSubscription): void
    {
        $missionSubscription->forceFill([
            'exempted_by' => null,
            'exempted_at' => null,
            'exemption_reason' => null,
        ]);
    }
}
