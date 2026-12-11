<?php

namespace App\Services\Wrapped\Sections;

use App\Enums\PRFMissionSubscriptionStatus;
use App\Models\Member;
use App\Models\MissionSubscription;
use App\Services\Wrapped\MemberMissions;

/**
 * Who the member served with. Shown in the apps only, never to supporters.
 */
class TeamSection
{
    /**
     * @return array{
     *     teammates_count: int,
     *     top_teammates: list<array{ulid: string, name: string, missions_together: int}>,
     * }
     */
    public function compute(Member $member, ?int $year): array
    {
        $missionsTogether = MissionSubscription::query()
            ->where('status', PRFMissionSubscriptionStatus::APPROVED)
            ->where('member_id', '!=', $member->id)
            ->whereIn('mission_id', MemberMissions::for($member, $year)->select('missions.id'))
            ->toBase()
            ->distinct()
            ->get(['member_id', 'mission_id'])
            ->countBy('member_id');

        $teammates = Member::query()
            ->whereIn('id', $missionsTogether->keys())
            ->orderBy('full_name')
            ->get(['id', 'ulid', 'full_name']);

        $top = $teammates
            ->map(fn(Member $teammate): array => [
                'ulid' => $teammate->ulid,
                'name' => (string) $teammate->full_name,
                'missions_together' => (int) $missionsTogether->get($teammate->id, 0),
            ])
            ->sortByDesc('missions_together')
            ->take(3)
            ->values()
            ->all();

        return [
            'teammates_count' => $teammates->count(),
            'top_teammates' => array_values($top),
        ];
    }
}
