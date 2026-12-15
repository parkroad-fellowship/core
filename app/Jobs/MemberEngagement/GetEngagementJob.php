<?php

namespace App\Jobs\MemberEngagement;

use App\Enums\PRFMissionSubscriptionStatus;
use App\Models\CourseMember;
use App\Models\Member;
use App\Models\MissionSubscription;
use App\Services\Wrapped\MemberMissions;
use App\Services\Wrapped\WrappedData;
use App\Services\Wrapped\WrappedStats;
use Carbon\Carbon;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Serves the engagement endpoint's original shape from the Wrapped figures.
 */
class GetEngagementJob
{
    use Dispatchable;

    public function __construct(
        public Member $member,
        public array $options = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(WrappedStats $stats): array
    {
        $member = $this->member;
        $options = $this->options;

        $includeBadges = isset($options['include_badges']) && (bool) $options['include_badges'];
        $includeComparativeStats =
            isset($options['include_comparative_stats']) && (bool) $options['include_comparative_stats'];
        $year = is_numeric($options['year'] ?? null) ? (int) $options['year'] : null;

        $figures = $stats->for($member, $year);

        $missionStats = $this->missionStats($figures, $year);
        $impactStats = $this->impactStats($figures);
        /** @var array{learning: array<string, mixed>, prayer: array<string, mixed>, events: array<string, mixed>} $beyond */
        $beyond = $figures->beyond;
        $learningStats = $beyond['learning'];
        $prayerStats = $beyond['prayer'];

        $result = [
            // Without what the figures loaded onto it, so the resource renders the member alone.
            'member' => $member->withoutRelations(),
            'member_name' => $member->full_name,
            'mission_stats' => $missionStats,
            'impact_stats' => $impactStats,
            'learning_stats' => $learningStats,
            'prayer_stats' => $prayerStats,
            'event_stats' => $beyond['events'],
            'generated_at' => now()->toIso8601String(),
        ];

        if ($includeBadges) {
            $result['badges'] = $this->calculateBadges($missionStats, $impactStats, $learningStats, $prayerStats);
        }

        if ($includeComparativeStats) {
            $result['comparative_stats'] = $this->calculateComparativeStats($member, $missionStats, $learningStats);
        }

        return $result;
    }

    /**
     * @return array{
     *     total_missions: int,
     *     approved_missions: int,
     *     mission_streak: int,
     *     favorite_mission_type: array{ulid: string, name: string}|null,
     *     schools_reached: int,
     *     mission_roles: list<array{role: string, count: int}>,
     *     completion_rate: float|int,
     * }
     */
    private function missionStats(WrappedData $figures, ?int $year): array
    {
        /**
         * @var array{
         *     missions_count: int,
         *     roles: list<array{role: int, label: string, count: int}>,
         *     favourite_mission_type: array{ulid: string, name: string, count: int}|null,
         * } $field
         */
        $field = $figures->field;
        /** @var array{schools_count: int} $reach */
        $reach = $figures->reach;

        $total = MemberMissions::subscribed($this->member, $year)->count();
        $approved = $field['missions_count'];
        $favourite = $field['favourite_mission_type'];

        return [
            'total_missions' => $total,
            'approved_missions' => $approved,
            'mission_streak' => $this->calculateMissionStreak($this->member, $year),
            'favorite_mission_type' => $favourite === null
                ? null
                : ['ulid' => $favourite['ulid'], 'name' => $favourite['name']],
            'schools_reached' => $reach['schools_count'],
            'mission_roles' => array_map(fn(array $role): array => [
                'role' => $role['label'],
                'count' => $role['count'],
            ], $field['roles']),
            'completion_rate' => $total > 0 ? round(($approved / $total) * 100, 2) : 0,
        ];
    }

    /**
     * @return array{
     *     souls_touched: int,
     *     decision_types: list<array{type: string, count: int}>,
     *     most_impactful_mission: array{ulid: string, theme: ?string, name: ?string, souls_count: int}|null,
     * }
     */
    private function impactStats(WrappedData $figures): array
    {
        /**
         * @var array{
         *     decisions_total: int,
         *     decisions_by_type: list<array{type: int, label: string, count: int}>,
         *     standout_mission: array{ulid: string, school: ?string, theme: ?string, date: string, decisions: int}|null,
         * } $impact
         */
        $impact = $figures->impact;
        $standout = $impact['standout_mission'];

        return [
            'souls_touched' => $impact['decisions_total'],
            'decision_types' => array_map(fn(array $decision): array => [
                'type' => $decision['label'],
                'count' => $decision['count'],
            ], $impact['decisions_by_type']),
            'most_impactful_mission' => $standout === null
                ? null
                : [
                    'ulid' => $standout['ulid'],
                    'theme' => $standout['theme'],
                    'name' => $standout['school'],
                    'souls_count' => $standout['decisions'],
                ],
        ];
    }

    /**
     * Calculate mission streak (consecutive approved missions).
     *
     * @deprecated Serves released apps only.
     */
    private function calculateMissionStreak(Member $member, ?int $year): int
    {
        $query = $member
            ->missionSubscriptions()
            ->where('mission_subscriptions.status', PRFMissionSubscriptionStatus::APPROVED)
            ->join('missions', 'mission_subscriptions.mission_id', '=', 'missions.id')
            ->orderBy('missions.start_date', 'desc');

        if ($year) {
            $query->whereYear('missions.start_date', $year);
        }

        $missions = $query->get(['missions.start_date']);

        if ($missions->isEmpty()) {
            return 0;
        }

        $streak = 1;
        $maxStreak = 1;

        for ($i = 1; $i < $missions->count(); $i++) {
            $currentDate = Carbon::parse($missions[$i - 1]->start_date);
            $nextDate = Carbon::parse($missions[$i]->start_date);

            // Check if missions are within reasonable consecutive timeframe (e.g., 90 days)
            $daysDiff = $currentDate->diffInDays($nextDate, absolute: true);

            if ($daysDiff <= 90) {
                $streak++;
                $maxStreak = max($maxStreak, $streak);
            } else {
                $streak = 1;
            }
        }

        return $maxStreak;
    }

    /**
     * Calculate achievement badges based on engagement levels.
     *
     * @deprecated Serves released apps only.
     */
    private function calculateBadges(
        array $missionStats,
        array $impactStats,
        array $learningStats,
        array $prayerStats,
    ): array {
        $badges = [];

        // Mission Veteran
        if ($missionStats['approved_missions'] >= 10) {
            $badges[] = [
                'name' => 'Mission Veteran',
                'description' => 'Participated in ' . $missionStats['approved_missions'] . '+ missions',
                'icon' => '🎖️',
                'earned_at' => now()->toIso8601String(),
            ];
        }

        // Soul Winner
        if ($impactStats['souls_touched'] >= 50) {
            $badges[] = [
                'name' => 'Soul Winner',
                'description' => 'Helped reach ' . $impactStats['souls_touched'] . '+ souls',
                'icon' => '👑',
                'earned_at' => now()->toIso8601String(),
            ];
        }

        // Learning Champion
        if ($learningStats['courses_completed'] >= 3) {
            $badges[] = [
                'name' => 'Learning Champion',
                'description' => 'Completed ' . $learningStats['courses_completed'] . '+ courses',
                'icon' => '📚',
                'earned_at' => now()->toIso8601String(),
            ];
        }

        // Prayer Warrior
        if ($prayerStats['prayer_responses'] >= 30) {
            $badges[] = [
                'name' => 'Prayer Warrior',
                'description' => 'Responded to ' . $prayerStats['prayer_responses'] . '+ prayer prompts',
                'icon' => '🙏',
                'earned_at' => now()->toIso8601String(),
            ];
        }

        // School Explorer
        if ($missionStats['schools_reached'] >= 5) {
            $badges[] = [
                'name' => 'School Explorer',
                'description' => 'Visited ' . $missionStats['schools_reached'] . '+ different schools',
                'icon' => '🗺️',
                'earned_at' => now()->toIso8601String(),
            ];
        }

        // Faithful Servant (streak)
        if ($missionStats['mission_streak'] >= 5) {
            $badges[] = [
                'name' => 'Faithful Servant',
                'description' => 'Maintained ' . $missionStats['mission_streak'] . '+ mission streak',
                'icon' => '⭐',
                'earned_at' => now()->toIso8601String(),
            ];
        }

        return $badges;
    }

    /**
     * Calculate comparative statistics against community averages.
     *
     * @deprecated Serves released apps only.
     */
    private function calculateComparativeStats(Member $member, array $missionStats, array $learningStats): array
    {
        // Calculate average missions per member
        $avgMissionsPerMember = MissionSubscription::query()
            ->where('status', PRFMissionSubscriptionStatus::APPROVED)
            ->groupBy('member_id')
            ->selectRaw('COUNT(*) as count')
            ->get()
            ->avg('count') ?? 0;

        // Calculate average courses per member
        $avgCoursesPerMember = CourseMember::query()
            ->groupBy('member_id')
            ->selectRaw('COUNT(*) as count')
            ->get()
            ->avg('count') ?? 0;

        $aboveAverage = [];

        if ($missionStats['approved_missions'] > $avgMissionsPerMember) {
            $aboveAverage[] = 'Mission Participation';
        }

        if ($learningStats['total_courses_enrolled'] > $avgCoursesPerMember) {
            $aboveAverage[] = 'Course Enrollment';
        }

        return [
            'avg_missions_per_member' => round($avgMissionsPerMember, 2),
            'member_missions' => $missionStats['approved_missions'],
            'avg_courses_per_member' => round($avgCoursesPerMember, 2),
            'member_courses' => $learningStats['total_courses_enrolled'],
            'above_average' => $aboveAverage,
        ];
    }
}
