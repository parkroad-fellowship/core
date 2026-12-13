<?php

namespace App\Services\Missions;

use App\Enums\PRFFeature;
use App\Enums\PRFMissionSubscriptionStatus;
use App\Exceptions\CourseworkMissing;
use App\Models\AppSetting;
use App\Models\Course;
use App\Models\MissionSubscription;
use Illuminate\Database\Eloquent\Collection;

/**
 * The coursework a mission recommends against what the member has completed. "Held" is derived
 * from this, never stored: applying is always allowed, approving is not while the switch is on.
 */
class CourseworkCheck
{
    /** Applications no longer waiting on approval, so nothing holds them. */
    public const NOT_HELD = [PRFMissionSubscriptionStatus::APPROVED, PRFMissionSubscriptionStatus::WITHDRAWN];

    /**
     * Read afresh each time; lists go through CourseworkLookup instead.
     *
     * @return Collection<int, Course>
     */
    public function missingFor(MissionSubscription $subscription): Collection
    {
        return new CourseworkLookup()->missing($subscription);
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
            !in_array($subscription->status, self::NOT_HELD, true)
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
