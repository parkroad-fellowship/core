<?php

namespace App\Services\Missions;

use App\Enums\PRFCompletionStatus;
use App\Enums\PRFFeature;
use App\Enums\PRFMissionSubscriptionStatus;
use App\Exceptions\CourseworkMissing;
use App\Models\AppSetting;
use App\Models\Course;
use App\Models\CourseMember;
use App\Models\CourseMission;
use App\Models\MissionSubscription;
use Illuminate\Database\Eloquent\Collection;

/**
 * The coursework a mission recommends against what the member has completed. "Held" is derived
 * from this, never stored: applying is always allowed, approving is not while the switch is on.
 */
class CourseworkCheck
{
    /**
     * @return Collection<int, Course>
     */
    public function missingFor(MissionSubscription $subscription): Collection
    {
        return Course::query()
            ->whereIn('id', CourseMission::query()->where('mission_id', $subscription->mission_id)->select('course_id'))
            ->whereNotIn(
                'id',
                CourseMember::query()
                    ->where('member_id', $subscription->member_id)
                    ->where('completion_status', PRFCompletionStatus::COMPLETE)
                    ->select('course_id'),
            )
            ->orderBy('name')
            ->get();
    }

    public function holdIsOn(): bool
    {
        return AppSetting::isFeatureEnabled(PRFFeature::HOLD_APPLICATIONS_FOR_COURSEWORK);
    }

    /**
     * @param  Collection<int, Course>|null  $missing  pass what missingFor() returned to save the query
     */
    public function isHeld(MissionSubscription $subscription, ?Collection $missing = null): bool
    {
        return (
            $subscription->status === PRFMissionSubscriptionStatus::PENDING
            && $subscription->exempted_at === null
            && $this->holdIsOn()
            && ($missing ?? $this->missingFor($subscription))->isNotEmpty()
        );
    }

    /**
     * @throws CourseworkMissing
     */
    public function ensureCanApprove(MissionSubscription $subscription): void
    {
        if (!$this->holdIsOn() || $subscription->exempted_at !== null) {
            return;
        }

        $missing = $this->missingFor($subscription);

        if ($missing->isNotEmpty()) {
            throw new CourseworkMissing($missing);
        }
    }
}
