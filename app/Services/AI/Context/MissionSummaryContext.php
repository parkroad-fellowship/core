<?php

namespace App\Services\AI\Context;

use App\Enums\PRFMissionStatus;
use App\Enums\PRFMissionSubscriptionStatus;
use App\Enums\PRFSoulDecisionType;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\MissionSubscription;
use App\Models\Soul;
use App\Services\Souls\SoulTotals;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Everything the executive summary is written from. Souls are only ever counted, never named.
 */
class MissionSummaryContext
{
    /**
     * @return array<string, mixed>
     */
    public static function for(Mission $mission): array
    {
        $mission->load([
            'missionType',
            'school.budgetEstimates.budgetEstimateEntries',
            'schoolTerm',
            'missionSubscriptions.member.profession',
            'missionSubscriptions.member.church',
            'debriefNotes',
            'missionQuestions',
            'souls.classGroup',
            'missionSessions.facilitator',
            'missionSessions.speaker',
            'missionSessions.classGroup',
            'accountingEvent.allocationEntries',
            'accountingEvent.refunds',
            'requisitions.requisitionItems.expenseCategory',
        ]);
        $mission->loadCount(['missionPhotos', 'missionVideos', 'offlineMembers']);

        return [
            'mission' => self::mission($mission),
            'team' => self::team($mission),
            'sessions' => self::sessions($mission),
            'souls_by_decision' => self::souls($mission),
            'questions' => $mission->missionQuestions->pluck('question')->all(),
            'debriefs' => $mission->debriefNotes->pluck('note')->all(),
            'finance' => self::finance($mission),
            'school_history' => self::schoolHistory($mission),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function mission(Mission $mission): array
    {
        return [
            'type' => $mission->missionType?->name,
            'school_term' => $mission->schoolTerm?->name,
            'theme' => $mission->theme,
            'status' => $mission->status->getLabel(),
            'school' => [
                'name' => $mission->school?->name,
                'total_students' => $mission->school?->total_students,
                'address' => $mission->school?->address,
                'institution_type' => self::label($mission->school?->getAttribute('institution_type')),
            ],
            'starts' => trim("{$mission->start_date->toDateString()} {$mission->start_time}"),
            'ends' => trim("{$mission->end_date->toDateString()} {$mission->end_time}"),
            'preparation_notes' => $mission->mission_prep_notes,
            'dressing_recommendations' => $mission->dressing_recommendations,
            'activity_recommendations' => $mission->activity_recommendations,
            'weather_recommendations' => $mission->weather_recommendations,
            'documentation' => [
                'photos' => $mission->mission_photos_count,
                'videos' => $mission->mission_videos_count,
                'debrief_notes' => $mission->debriefNotes->count(),
                'sessions_with_notes' => $mission
                    ->missionSessions
                    ->filter(fn(MissionSession $session) => filled($session->notes))
                    ->count(),
                'sessions' => $mission->missionSessions->count(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function team(Mission $mission): array
    {
        $subscriptions = $mission->missionSubscriptions;
        $approved = $subscriptions->where('status', PRFMissionSubscriptionStatus::APPROVED)->values()->all();
        $each = fn(callable $pick): array => self::tally(array_map($pick, $approved));

        return [
            'capacity' => $mission->capacity,
            'approved' => count($approved),
            'offline_members' => $mission->offline_members_count,
            'by_role' => $each(fn(MissionSubscription $subscription) => $subscription->mission_role?->getLabel()),
            'by_status' => self::tally(array_map(
                fn(MissionSubscription $subscription) => $subscription->status->getLabel(),
                $subscriptions->all(),
            )),
            'professions' => $each(fn(MissionSubscription $subscription) => $subscription->member?->profession?->name),
            'churches' => $each(fn(MissionSubscription $subscription) => $subscription->member?->church?->name),
            'genders' => $each(fn(
                MissionSubscription $subscription,
            ) => self::label($subscription->member?->getAttribute('gender'))),
            'attendance' => $subscriptions
                ->map(fn(MissionSubscription $subscription): array => [
                    'name' => $subscription->member?->full_name,
                    'role' => $subscription->mission_role?->getLabel(),
                    'status' => $subscription->status->getLabel(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function sessions(Mission $mission): array
    {
        return $mission
            ->missionSessions
            ->sortBy('order')
            ->map(fn(MissionSession $session): array => [
                'order' => $session->order,
                'class_group' => $session->classGroup?->name,
                'facilitator' => $session->facilitator?->full_name,
                'speaker' => $session->speaker?->full_name,
                'starts_at' => $session->starts_at,
                'ends_at' => $session->ends_at,
                'notes' => $session->notes,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function souls(Mission $mission): array
    {
        $byClassGroup = [];

        foreach ($mission->souls->groupBy(fn(Soul $soul) => $soul->classGroup->name ?? 'Unknown') as $name => $souls) {
            $byClassGroup[$name] = self::byDecision($souls);
        }

        $totals = SoulTotals::forMission($mission);
        $byDecision = [];

        foreach ($totals->byDecision as $type => $figures) {
            $byDecision[PRFSoulDecisionType::from($type)->getLabel()] = $figures['total'];
        }

        return [
            'total' => $totals->total,
            'by_decision' => $byDecision,
            // Class groups are only known for the people recorded by name.
            'named_by_class_group' => $byClassGroup,
        ];
    }

    /**
     * @param  iterable<Soul>  $souls
     * @return array<string, int>
     */
    private static function byDecision(iterable $souls): array
    {
        $labels = [];

        foreach ($souls as $soul) {
            $labels[] = self::label($soul->getAttribute('decision_type'));
        }

        return self::tally($labels);
    }

    /**
     * @return array<string, mixed>
     */
    private static function finance(Mission $mission): array
    {
        $event = $mission->accountingEvent;
        $allocated = self::shillings($event?->allocationEntries->sum('amount'));
        $spent = $allocated - self::shillings($event?->refunds->sum('amount'));
        $budgeted = self::shillings(
            $mission
                ->school
                ?->budgetEstimates
                ->flatMap(fn($estimate) => $estimate->budgetEstimateEntries)
                ->sum('amount'),
        );

        return [
            'allocated_kes' => $event === null ? null : $allocated,
            'spent_kes' => $event === null ? null : $spent,
            'budgeted_kes' => $budgeted > 0 ? $budgeted : null,
            'requested_by_category_kes' => $mission
                ->requisitions
                ->flatMap(fn($requisition) => $requisition->requisitionItems)
                ->groupBy('expenseCategory.name')
                ->map(fn($items) => $items->sum('amount'))
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function schoolHistory(Mission $mission): array
    {
        $previous = blank($mission->school_id)
            ? new EloquentCollection()
            : Mission::query()
                ->where('school_id', $mission->school_id)
                ->whereKeyNot($mission->getKey())
                ->orderByDesc('start_date')
                ->withCount(['missionSubscriptions', 'missionSessions'])
                ->get();

        $souls = SoulTotals::perMission(Mission::query()->whereKey($previous->modelKeys()));
        $totalOf = fn(Mission $past): int => $souls->get($past->id)->total ?? 0;
        // Figures across missions count serviced ones only; each row below is that mission's own total.
        $serviced = $previous->filter(fn(Mission $past): bool => $past->status->is(PRFMissionStatus::SERVICED));

        return [
            'previous_missions' => $previous->count(),
            'serviced_missions' => $serviced->count(),
            'total_souls' => $serviced->sum($totalOf),
            'average_souls' => round((float) $serviced->avg($totalOf), 1),
            'average_team_size' => round((float) $previous->avg('mission_subscriptions_count'), 1),
            'average_sessions' => round((float) $previous->avg('mission_sessions_count'), 1),
            'missions' => $previous->map(fn(Mission $past): array => [
                'date' => $past->start_date->toDateString(),
                'theme' => $past->theme,
                'status' => $past->status->getLabel(),
                'souls' => $totalOf($past),
                'team' => $past->mission_subscriptions_count,
                'sessions' => $past->mission_sessions_count,
            ])->all(),
            'previous_executive_summary' => $previous->first()?->executive_summary,
        ];
    }

    /**
     * @param  iterable<mixed>  $labels
     * @return array<string, int>
     */
    private static function tally(iterable $labels): array
    {
        $counts = [];

        foreach ($labels as $label) {
            $key = is_string($label) ? $label : 'Unknown';
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    private static function label(mixed $value): ?string
    {
        $label = is_object($value) && method_exists($value, 'getLabel') ? $value->getLabel() : null;

        return is_string($label) ? $label : null;
    }

    private static function shillings(mixed $sum): int
    {
        return is_numeric($sum) ? (int) $sum : 0;
    }
}
