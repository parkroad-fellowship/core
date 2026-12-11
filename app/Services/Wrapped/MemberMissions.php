<?php

namespace App\Services\Wrapped;

use App\Enums\PRFMissionStatus;
use App\Enums\PRFMissionSubscriptionStatus;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionSubscription;
use Illuminate\Database\Eloquent\Builder;

/**
 * A mission counts for a member in a year when their subscription is approved, the mission is
 * serviced and its start date falls in that year; this class is the only place that rule is written.
 */
class MemberMissions
{
    /**
     * A null year means all time.
     *
     * @return Builder<Mission>
     */
    public static function for(Member $member, ?int $year = null): Builder
    {
        return self::serviced(self::attended($member), $year);
    }

    /**
     * Missions that count for the member in any year earlier than the given one.
     *
     * @return Builder<Mission>
     */
    public static function before(Member $member, int $year): Builder
    {
        return self::attended($member)->whereDate('start_date', '<', "{$year}-01-01");
    }

    /**
     * Members with at least one mission that counts in the year.
     *
     * @return Builder<Member>
     */
    public static function participants(int $year): Builder
    {
        return Member::query()->whereHas('missionSubscriptions', function (Builder $subscriptions) use ($year): void {
            $subscriptions->where(
                'status',
                PRFMissionSubscriptionStatus::APPROVED,
            )->whereHas('mission', function (Builder $missions) use ($year): void {
                self::serviced($missions, $year);
            });
        });
    }

    /**
     * Every subscription of the member, whatever its status or the mission's. A null year means all time.
     *
     * @return Builder<MissionSubscription>
     */
    public static function subscribed(Member $member, ?int $year = null): Builder
    {
        return MissionSubscription::query()
            ->where('member_id', $member->id)
            ->whereHas('mission', function (Builder $missions) use ($year): void {
                if ($year !== null) {
                    $missions->whereYear('start_date', $year);
                }
            });
    }

    /**
     * @return Builder<Mission>
     */
    private static function attended(Member $member): Builder
    {
        return self::serviced(Mission::query())
            ->whereHas('missionSubscriptions', function (Builder $subscriptions) use ($member): void {
                $subscriptions->where('member_id', $member->id)->where(
                    'status',
                    PRFMissionSubscriptionStatus::APPROVED,
                );
            });
    }

    /**
     * @param  Builder<Mission>  $query
     * @return Builder<Mission>
     */
    private static function serviced(Builder $query, ?int $year = null): Builder
    {
        $query->where('status', PRFMissionStatus::SERVICED);

        if ($year !== null) {
            $query->whereYear('start_date', $year);
        }

        return $query;
    }
}
