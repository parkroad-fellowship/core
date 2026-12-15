<?php

namespace App\Console\Commands\Finance;

use App\Console\Concerns\RunsForEachTenant;
use App\Enums\PRFApprovalStatus;
use App\Jobs\Requisition\GenerateApprovalExportJob;
use App\Models\Requisition;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Corrects requisitions saved before totals and payment amounts were kept in step with the items.
 *
 * A requisition with no items but a typed total or payment amount is left alone (either would be
 * zeroed): it is listed for the owner to decide. Every replaced figure is kept in the activity log
 * and the application log. Money already recorded at approval is not changed. A sheet rebuild that
 * failed after its amounts were corrected is retried with --rebuild-sheets; no notice is sent.
 */
class RepairRequisitionAmountsCommand extends Command
{
    use RunsForEachTenant;

    protected $signature = 'prf:requisitions:repair-amounts
        {--dry-run : List what would change without saving}
        {--rebuild-sheets : Also rebuild the approval sheets of approved requisitions whose amounts are already right}';

    protected $description = 'Re-sum stale requisition totals and payment amounts, and rebuild approved sheets';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $rebuildSheets = (bool) $this->option('rebuild-sheets');
        $undecided = [];

        $this->forEachTenant(
            function (Tenant $tenant) use ($dryRun, $rebuildSheets, &$undecided): void {
                Requisition::query()
                    ->lazyById()
                    ->each(function (Requisition $requisition) use (
                        $tenant,
                        $dryRun,
                        $rebuildSheets,
                        &$undecided,
                    ): void {
                        $label = "{$tenant->name}: requisition {$requisition->ulid}";

                        $rebuild = $this->repair($requisition->id, $label, $dryRun, $rebuildSheets, $undecided);

                        if (!$rebuild) {
                            return;
                        }

                        $this->line("{$label}: " . ($dryRun ? 'would rebuild' : 'rebuilding') . ' the approval sheet');

                        // After the commit, so the sheet shows the corrected amounts.
                        if (!$dryRun) {
                            GenerateApprovalExportJob::dispatch($requisition->id, notify: false);
                        }
                    });
            },
            activeOnly: false,
        );

        if ($undecided !== []) {
            $this->line("Needs the owner's decision (no items, left unchanged):");

            foreach ($undecided as $line) {
                $this->line($line);
            }
        }

        return $this->tenantExitCode();
    }

    /**
     * Reads, corrects and logs the amounts under the requisition's lock, so an item saved meanwhile
     * cannot change them unseen. True when the approval sheet should be rebuilt.
     *
     * @param  list<string>  $undecided
     */
    private function repair(int $id, string $label, bool $dryRun, bool $rebuildSheets, array &$undecided): bool
    {
        return DB::transaction(function () use ($id, $label, $dryRun, $rebuildSheets, &$undecided): bool {
            $requisition = Requisition::query()->whereKey($id)->lockForUpdate()->first();

            if ($requisition === null) {
                return false;
            }

            // Requisition before instruction, the order item changes take.
            $paymentInstruction = $requisition->paymentInstruction()->lockForUpdate()->first();
            $amount = $paymentInstruction?->amount;

            // Without items there is nothing to check a typed figure against.
            if (
                $requisition->requisitionItems()->doesntExist()
                && ($requisition->total_amount !== 0 || (int) $amount !== 0)
            ) {
                $shownAmount = $amount ?? 'none';
                $undecided[] = "{$label}: total {$requisition->total_amount}, payment amount {$shownAmount}";

                return false;
            }

            $total = (int) $requisition->requisitionItems()->sum('total_price');
            $approved = $requisition->approval_status === PRFApprovalStatus::APPROVED;

            $totalIsStale = $requisition->total_amount !== $total;
            $amountIsStale = $paymentInstruction !== null && $amount !== $total;

            // A sheet whose rebuild failed on an earlier run is only rebuilt when asked: the amounts
            // are right by then.
            if (!$totalIsStale && !$amountIsStale) {
                return $rebuildSheets && $approved;
            }

            $verb = $dryRun ? 'would set' : 'set';
            $note = $approved ? ' (approved: the money recorded at approval is not changed)' : '';
            $oldTotal = $requisition->total_amount;

            if ($totalIsStale) {
                $this->line("{$label}: {$verb} total {$oldTotal} -> {$total}{$note}");
            }

            if ($amountIsStale) {
                $this->line("{$label}: {$verb} payment amount {$amount} -> {$total}{$note}");
            }

            if (!$dryRun) {
                // Re-summing the total also updates the payment amount; saving the payment details
                // alone copies the stored total.
                $totalIsStale ? $requisition->recalculateTotal() : $paymentInstruction?->update(['amount' => $total]);

                if ($totalIsStale) {
                    $this->keepOldValue($requisition, 'total_amount', $oldTotal, $total);
                }

                if ($amountIsStale) {
                    $this->keepOldValue($paymentInstruction, 'amount', $amount, $total);
                }
            }

            return $approved;
        });
    }

    private function keepOldValue(Model $model, string $attribute, ?int $old, int $new): void
    {
        $change = ['old' => [$attribute => $old], 'attributes' => [$attribute => $new]];

        activity()->performedOn($model)->withProperties($change)->log('Requisition amounts repaired');

        Log::info('Requisition amounts repaired', [
            'tenant' => tenant('id'),
            'model' => $model::class,
            'ulid' => $model->getAttribute('ulid'),
            ...$change,
        ]);
    }
}
