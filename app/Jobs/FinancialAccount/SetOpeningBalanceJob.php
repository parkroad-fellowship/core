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
use RuntimeException;

/**
 * Brings an account to what it held on a date. Setting it again replaces the lines set before, and
 * the opening lines imported for that year or later ones, which would count the money twice. Those
 * imported for earlier years are history and stay, and what the books already carry to that date
 * is taken off, so only the difference is posted. Replaced lines can't be restored.
 */
class SetOpeningBalanceJob
{
    use Dispatchable;

    /** How many imported opening lines the last run removed. */
    public int $importedRemoved = 0;

    /** What the books held before the as-at date, without the replaced lines. */
    public int $carried = 0;

    /**
     * @param  array{financial_account_ulid: string, amount: int, transacted_on: string, description?: string|null, recorded_by?: int|null}  $data  `amount` is negative for an overdrawn account
     */
    public function __construct(
        public array $data,
    ) {}

    /**
     * The line posted, or null when the books already held the amount.
     */
    public function handle(ChartOfAccounts $chart): ?LedgerEntry
    {
        $category = $chart->openingBalance();
        $asAt = Carbon::parse($this->data['transacted_on'])->startOfDay();

        return DB::transaction(function () use ($category, $asAt): ?LedgerEntry {
            // Locked, so two submissions cannot each keep their own line.
            $account = FinancialAccount::query()
                ->where('ulid', $this->data['financial_account_ulid'])
                ->lockForUpdate()
                ->firstOrFail();

            // Lines deleted by hand are marked too, so none can be restored over the new one.
            $account
                ->ledgerEntries()
                ->withTrashed()
                ->where('ledger_category_id', $category->id)
                ->where(fn(Builder $lines) => $lines
                    ->whereNull('source_key')
                    ->orWhere('source_key', 'not like', 'import:%')
                    ->orWhereDate('transacted_on', '>=', $asAt->copy()->startOfYear()->toDateString()))
                ->get()
                ->each(function (LedgerEntry $entry): void {
                    $wasLive = !$entry->trashed();

                    if ($wasLive && str_starts_with((string) $entry->source_key, 'import:')) {
                        $this->importedRemoved++;
                    }

                    $entry->forgetImportedRow();

                    if ($wasLive) {
                        $entry->delete();
                    }
                });

            $this->carried = (int) FinancialAccount::query()
                ->withBalance($asAt->copy()->subDay())
                ->whereKey($account->id)
                ->firstOrFail()
                ->balance;

            $amount = $this->data['amount'] - $this->carried;

            // With no line to show for it, the decision is kept on the account, or the next import
            // would post the workbook's figure. A line posted for the year says it instead.
            if ($amount === 0) {
                $account->forceFill(['opening_set_on' => $asAt])->save();

                return null;
            }

            if ($account->opening_set_on?->year === $asAt->year) {
                $account->forceFill(['opening_set_on' => null])->save();
            }

            $line = CreateLedgerEntryJob::dispatchSync([
                'financial_account_ulid' => $account->ulid,
                'ledger_category_ulid' => $category->ulid,
                'amount' => abs($amount),
                'flow' => ($amount < 0 ? PRFLedgerFlow::PAYMENT : PRFLedgerFlow::RECEIPT)->value,
                'transacted_on' => $this->data['transacted_on'],
                'description' => $this->data['description'] ?? 'Opening balance',
                'recorded_by' => $this->data['recorded_by'] ?? null,
            ]);

            throw_unless($line instanceof LedgerEntry, RuntimeException::class, 'The opening balance was not posted.');

            return $line;
        });
    }
}
