<?php

namespace App\Services\Finance;

use App\Enums\PRFCompletionStatus;
use App\Enums\PRFLedgerCategoryKind;
use App\Enums\PRFLedgerFlow;
use App\Enums\PRFMissionStatus;
use App\Enums\PRFSoulDecisionType;
use App\Models\CourseMember;
use App\Models\LedgerEntry;
use App\Models\Mission;
use App\Services\Souls\SoulTotals;
use Illuminate\Support\Carbon;

/**
 * What the fellowship's giving achieved in a period: missions, students, souls and discipleship.
 */
class ImpactSummaryService
{
    public function for(Carbon $from, Carbon $to): ImpactSummary
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->endOfDay();

        $missions = Mission::query()
            ->where('status', PRFMissionStatus::SERVICED)
            ->whereBetween('start_date', [$from, $to]);

        $souls = SoulTotals::forMissions(clone $missions);

        return new ImpactSummary(
            from: $from,
            to: $to,
            missionsServiced: (clone $missions)->count(),
            studentsReached: (int) (clone $missions)->join('schools', 'schools.id', '=', 'missions.school_id')->sum(
                'schools.total_students',
            ),
            souls: $souls->total,
            decisions: collect($souls->byDecision)
                ->mapWithKeys(fn(array $figures, int $type): array => [
                    PRFSoulDecisionType::from($type)->getLabel() => $figures['total'],
                ])->all(),
            inDiscipleship: CourseMember::query()->where('completion_status', PRFCompletionStatus::INCOMPLETE)->count(),
            incomeReceived: (int) LedgerEntry::query()
                ->where('flow', PRFLedgerFlow::RECEIPT)
                ->ofKind(PRFLedgerCategoryKind::INCOME)
                ->between($from, $to)
                ->sum('amount'),
        );
    }

    /**
     * Year to date, which is what receipts share with givers. Worked out once per request, tenant
     * and date, so listing many givers to thank does not repeat the totals for each.
     */
    public function yearToDate(?Carbon $asOf = null): ImpactSummary
    {
        $date = ($asOf ?? Carbon::today())->toDateString();
        $tenantKey = tenant('id');
        $tenantId = is_scalar($tenantKey) ? (string) $tenantKey : '';

        return once(static function () use ($date, $tenantId): ImpactSummary {
            $to = Carbon::parse($date);

            return app(self::class)->for($to->copy()->startOfYear(), $to);
        });
    }
}
