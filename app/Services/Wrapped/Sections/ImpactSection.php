<?php

namespace App\Services\Wrapped\Sections;

use App\Enums\PRFSoulDecisionType;
use App\Models\Member;
use App\Models\Mission;
use App\Services\Souls\SoulSummary;
use App\Services\Souls\SoulTotals;
use App\Services\Wrapped\MemberMissions;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the member's missions achieved. These are team outcomes.
 */
class ImpactSection
{
    /**
     * @return array{
     *     decisions_total: int,
     *     decisions_by_type: list<array{type: int, label: string, count: int}>,
     *     standout_mission: array{ulid: string, school: ?string, theme: ?string, date: string, decisions: int}|null,
     * }
     */
    public function compute(Member $member, ?int $year): array
    {
        $missions = MemberMissions::for($member, $year);
        $totals = SoulTotals::forMissions($missions);

        $byType = [];

        foreach ($totals->byDecision as $type => $figures) {
            if ($figures['total'] > 0) {
                $byType[] = [
                    'type' => $type,
                    'label' => PRFSoulDecisionType::from($type)->getLabel(),
                    'count' => $figures['total'],
                ];
            }
        }

        return [
            'decisions_total' => $totals->total,
            'decisions_by_type' => $byType,
            'standout_mission' => $totals->total > 0 ? $this->standoutMission($missions) : null,
        ];
    }

    /**
     * Ties go to the earlier mission.
     *
     * @param  Builder<Mission>  $missions
     * @return array{ulid: string, school: ?string, theme: ?string, date: string, decisions: int}|null
     */
    private function standoutMission(Builder $missions): ?array
    {
        $decisions = SoulTotals::perMission($missions)->map(fn(SoulSummary $summary): int => $summary->total);
        $highest = $decisions->max();

        $mission = Mission::query()
            ->with('school')
            ->whereIn('id', $decisions->filter(fn(int $total): bool => $total === $highest)->keys())
            ->orderBy('start_date')
            ->orderBy('id')
            ->first();

        if ($mission === null) {
            return null;
        }

        return [
            'ulid' => $mission->ulid,
            'school' => $mission->school?->name,
            'theme' => $mission->theme,
            'date' => $mission->start_date->format('Y-m-d'),
            'decisions' => $decisions->get($mission->id, 0),
        ];
    }
}
