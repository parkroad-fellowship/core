<?php

namespace App\Services\Wrapped\Sections;

use App\Enums\PRFMissionRole;
use App\Enums\PRFMissionSubscriptionStatus;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\MissionSubscription;
use App\Models\MissionType;
use App\Services\Wrapped\MemberMissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the member gave: time, sessions and roles on their missions.
 */
class FieldSection
{
    /**
     * @return array{
     *     missions_count: int,
     *     days_on_field: int,
     *     sessions_facilitated: int,
     *     hours_facilitating: float,
     *     roles: list<array{role: int, label: string, count: int}>,
     *     first_mission: array{ulid: string, school: ?string, date: string}|null,
     *     busiest_month: array{month: int, count: int}|null,
     *     longest_streak: int,
     *     favourite_mission_type: array{ulid: string, name: string, count: int}|null,
     * }
     */
    public function compute(Member $member, ?int $year): array
    {
        $missions = MemberMissions::for($member, $year);

        $rows = (clone $missions)
            ->select(['start_date', 'end_date', 'mission_type_id'])
            ->toBase()
            ->get()
            ->map(function (object $row): array {
                /** @var object{start_date: string, end_date: ?string, mission_type_id: int|string|null} $row */
                $start = Carbon::parse($row->start_date);

                return [
                    'start' => $start,
                    'days' => $row->end_date === null
                        ? 1
                        : (int) $start->diffInDays(Carbon::parse($row->end_date), absolute: true) + 1,
                    'mission_type_id' => $row->mission_type_id === null ? null : (int) $row->mission_type_id,
                ];
            });

        $starts = $rows->map(fn(array $row): Carbon => $row['start']);
        $typeIds = $rows->map(fn(array $row): ?int => $row['mission_type_id']);

        $sessions = MissionSession::query()
            ->where('facilitator_id', $member->id)
            ->whereIn('mission_id', (clone $missions)->select('missions.id'));

        return [
            'missions_count' => $rows->count(),
            'days_on_field' => (int) $rows->sum(fn(array $row): int => $row['days']),
            'sessions_facilitated' => (clone $sessions)->count(),
            'hours_facilitating' => $this->hours($sessions),
            'roles' => $this->roles($member, $missions),
            'first_mission' => $this->firstMission($missions),
            'busiest_month' => $this->busiestMonth($starts),
            'longest_streak' => $this->longestStreak($starts),
            'favourite_mission_type' => $this->favouriteMissionType($typeIds),
        ];
    }

    /**
     * Sessions missing either time are left out.
     *
     * @param  Builder<MissionSession>  $sessions
     */
    private function hours(Builder $sessions): float
    {
        $seconds = (clone $sessions)
            ->whereNotNull('starts_at')
            ->whereNotNull('ends_at')
            ->toBase()
            ->get(['starts_at', 'ends_at'])
            ->sum(function (object $row): int {
                /** @var object{starts_at: string, ends_at: string} $row */
                return max(0, (int) Carbon::parse($row->starts_at)->diffInSeconds(Carbon::parse($row->ends_at)));
            });

        return round($seconds / 3600, 1);
    }

    /**
     * @param  Builder<Mission>  $missions
     * @return list<array{role: int, label: string, count: int}>
     */
    private function roles(Member $member, Builder $missions): array
    {
        $counts = MissionSubscription::query()
            ->where('member_id', $member->id)
            ->where('status', PRFMissionSubscriptionStatus::APPROVED)
            ->whereIn('mission_id', (clone $missions)->select('missions.id'))
            ->whereNotNull('mission_role')
            ->orderBy('mission_role')
            ->toBase()
            ->pluck('mission_role')
            ->countBy()
            ->sortDesc();

        $roles = [];

        foreach ($counts as $value => $count) {
            $role = PRFMissionRole::from((int) $value);

            $roles[] = ['role' => $role->value, 'label' => $role->getLabel(), 'count' => $count];
        }

        return $roles;
    }

    /**
     * @param  Builder<Mission>  $missions
     * @return array{ulid: string, school: ?string, date: string}|null
     */
    private function firstMission(Builder $missions): ?array
    {
        $mission = (clone $missions)->with('school')->orderBy('start_date')->orderBy('id')->first();

        if ($mission === null) {
            return null;
        }

        return [
            'ulid' => $mission->ulid,
            'school' => $mission->school?->name,
            'date' => $mission->start_date->format('Y-m-d'),
        ];
    }

    /**
     * Ties go to the earlier month.
     *
     * @param  Collection<int, Carbon>  $starts
     * @return array{month: int, count: int}|null
     */
    private function busiestMonth(Collection $starts): ?array
    {
        $counts = $starts->countBy(fn(Carbon $start): int => $start->month)->sortKeys();

        $busiest = null;

        foreach ($counts as $month => $count) {
            if ($busiest === null || $count > $busiest['count']) {
                $busiest = ['month' => (int) $month, 'count' => $count];
            }
        }

        return $busiest;
    }

    /**
     * Consecutive calendar months, continuing from December into January.
     *
     * @param  Collection<int, Carbon>  $starts
     */
    private function longestStreak(Collection $starts): int
    {
        $months = $starts
            ->map(fn(Carbon $start): int => ($start->year * 12) + $start->month)
            ->unique()
            ->sort();

        $longest = 0;
        $current = 0;
        $previous = null;

        foreach ($months as $month) {
            $current = $previous !== null && $month === ($previous + 1) ? $current + 1 : 1;
            $longest = max($longest, $current);
            $previous = $month;
        }

        return $longest;
    }

    /**
     * Ties go to the first name alphabetically.
     *
     * @param  Collection<int, int|null>  $typeIds
     * @return array{ulid: string, name: string, count: int}|null
     */
    private function favouriteMissionType(Collection $typeIds): ?array
    {
        $counts = $typeIds->filter()->countBy();

        $type = MissionType::query()
            ->whereIn('id', $counts->keys())
            ->orderBy('name')
            ->get()
            ->sortByDesc(fn(MissionType $type): int => $counts->get($type->id, 0))
            ->first();

        if ($type === null) {
            return null;
        }

        return ['ulid' => $type->ulid, 'name' => $type->name, 'count' => $counts->get($type->id, 0)];
    }
}
