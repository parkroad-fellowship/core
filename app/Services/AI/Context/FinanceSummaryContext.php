<?php

namespace App\Services\AI\Context;

use App\Enums\PRFFinancialReportType;
use App\Models\FinancialReport;
use App\Services\Finance\AccountabilityRow;
use App\Services\Finance\AccountabilityService;
use App\Services\Finance\FinancialStatements;
use App\Services\Finance\ImpactSummaryService;
use Illuminate\Support\Carbon;

/**
 * What the finance narrative is written from. Totals only: this goes out with reports shared
 * widely, so no giver, member or soul is ever named.
 */
class FinanceSummaryContext
{
    /**
     * @return array<string, mixed>
     */
    public static function for(FinancialReport $report): array
    {
        $from = $report->period_start->copy()->startOfDay();
        $to = $report->period_end->copy()->endOfDay();
        $statements = new FinancialStatements();
        $statement = $statements->incomeStatement($from, $to);

        $context = [
            'report' => $report->type->getLabel(),
            'currency' => 'KES',
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'income_by_line' => $statement['receipts'],
            'spending_by_desk' => $statement['expenditure'],
            'balances' => self::balances($statements, $from, $to),
        ];

        return match ($report->type) {
            PRFFinancialReportType::IMPACT_SUMMARY => [...$context, 'ministry' => self::ministry($from, $to)],
            PRFFinancialReportType::MONTHLY_ACCOUNTABILITY => [
                ...$context,
                'accountability' => self::accountability($from, $to),
            ],
            default => $context,
        };
    }

    /**
     * @return list<array{account: string, opening: int, receipts: int, payments: int, closing: int}>
     */
    private static function balances(FinancialStatements $statements, Carbon $from, Carbon $to): array
    {
        $balances = [];

        foreach ($statements->cashBalances($from, $to) as $row) {
            $balances[] = [
                'account' => (string) $row['account']->name,
                'opening' => $row['opening'],
                'receipts' => $row['receipts'],
                'payments' => $row['payments'],
                'closing' => $row['closing'],
            ];
        }

        return $balances;
    }

    /**
     * @return array<string, mixed>
     */
    private static function ministry(Carbon $from, Carbon $to): array
    {
        $impact = new ImpactSummaryService()->for($from, $to);

        return [
            'missions_serviced' => $impact->missionsServiced,
            'students_reached' => $impact->studentsReached,
            'souls' => $impact->souls,
            'decisions' => $impact->decisions,
            'in_discipleship' => $impact->inDiscipleship,
        ];
    }

    /**
     * @return array<string, int>
     */
    private static function accountability(Carbon $from, Carbon $to): array
    {
        $rows = new AccountabilityService()->between($from, $to);

        return [
            'events' => $rows->count(),
            'disbursed' => (int) $rows->sum(fn(AccountabilityRow $row) => $row->disbursed),
            'spent' => (int) $rows->sum(fn(AccountabilityRow $row) => $row->totalExpenses()),
            'tokens' => (int) $rows->sum(fn(AccountabilityRow $row) => $row->tokens),
            'refunded' => (int) $rows->sum(fn(AccountabilityRow $row) => $row->refunded),
            'outstanding' => (int) $rows->sum(fn(AccountabilityRow $row) => $row->balance()),
            'events_needing_attention' => $rows->filter(fn(AccountabilityRow $row) => $row->balance() !== 0)->count(),
        ];
    }
}
