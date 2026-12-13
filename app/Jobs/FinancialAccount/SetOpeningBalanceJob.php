<?php

namespace App\Jobs\FinancialAccount;

use App\Enums\PRFLedgerFlow;
use App\Jobs\LedgerEntry\CreateJob as CreateLedgerEntryJob;
use App\Models\FinancialAccount;
use App\Models\LedgerEntry;
use App\Services\Finance\ChartOfAccounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Posts what an account held when its cashbook was opened. Setting it again replaces the lines set
 * before, and the opening lines imported for that year or later ones, which would count the money
 * twice. Those imported for earlier years are history and stay.
 */
class SetOpeningBalanceJob
{
    use Dispatchable;

    /** How many imported opening lines the last run removed. */
    public int $importedRemoved = 0;

    /**
     * @param  array{financial_account_ulid: string, amount: int, transacted_on: string, description?: string|null, recorded_by?: int|null}  $data  `amount` is negative for an overdrawn account
     */
    public function __construct(
        public array $data,
    ) {}

    public function handle(ChartOfAccounts $chart): LedgerEntry
    {
        $category = $chart->openingBalance();

        return DB::transaction(function () use ($category): LedgerEntry {
            // Locked, so two submissions cannot each keep their own line.
            $account = FinancialAccount::query()
                ->where('ulid', $this->data['financial_account_ulid'])
                ->lockForUpdate()
                ->firstOrFail();

            $account
                ->ledgerEntries()
                ->where('ledger_category_id', $category->id)
                ->where(fn(Builder $lines) => $lines
                    ->whereNull('source_key')
                    ->orWhere('source_key', 'not like', 'import:%')
                    ->orWhereDate(
                        'transacted_on',
                        '>=',
                        Carbon::parse($this->data['transacted_on'])->startOfYear()->toDateString(),
                    ))
                ->get()
                ->each(function (LedgerEntry $entry): void {
                    if (str_starts_with((string) $entry->source_key, 'import:')) {
                        $entry->forgetImportedRow();
                        $this->importedRemoved++;
                    }

                    $entry->delete();
                });

            $amount = $this->data['amount'];

            return CreateLedgerEntryJob::dispatchSync([
                'financial_account_ulid' => $account->ulid,
                'ledger_category_ulid' => $category->ulid,
                'amount' => abs($amount),
                'flow' => ($amount < 0 ? PRFLedgerFlow::PAYMENT : PRFLedgerFlow::RECEIPT)->value,
                'transacted_on' => $this->data['transacted_on'],
                'description' => $this->data['description'] ?? 'Opening balance',
                'recorded_by' => $this->data['recorded_by'] ?? null,
            ]);
        });
    }
}
