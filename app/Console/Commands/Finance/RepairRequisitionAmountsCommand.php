<?php

namespace App\Console\Commands\Finance;

use App\Console\Concerns\RunsForEachTenant;
use App\Enums\PRFApprovalStatus;
use App\Jobs\Requisition\GenerateApprovalExportJob;
use App\Models\Requisition;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Corrects requisitions saved before totals and payment amounts were kept in step with the items.
 *
 * A requisition with no items but a typed total or payment amount is left alone (either would be
 * zeroed): it is listed for the owner to decide. Every replaced figure is kept in the activity log
 * and the application log. Money already recorded at approval is not changed.
 */
class RepairRequisitionAmountsCommand extends Command
{
    use RunsForEachTenant;

    protected $signature = 'prf:requisitions:repair-amounts {--dry-run : List what would change without saving}';

    protected $description = 'Re-sum stale requisition totals and payment amounts, and rebuild approved sheets';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $undecided = [];

        $this->forEachTenant(
            function (Tenant $tenant) use ($dryRun, &$undecided): void {
                Requisition::query()
                    ->withCount('requisitionItems')
                    ->withSum('requisitionItems', 'total_price')
                    ->with('paymentInstruction')
                    ->lazyById()
                    ->each(function (Requisition $requisition) use ($tenant, $dryRun, &$undecided): void {
                        $label = "{$tenant->name}: requisition {$requisition->ulid}";

                        $hasNoItems = (int) $requisition->getAttribute('requisition_items_count') === 0;
                        $amount = $requisition->paymentInstruction?->amount;

                        // Without items there is nothing to check a typed figure against.
                        if ($hasNoItems && ($requisition->total_amount !== 0 || (int) $amount !== 0)) {
                            $amount ??= 'none';
                            $undecided[] = "{$label}: total {$requisition->total_amount}, payment amount {$amount}";

                            return;
                        }

                        $this->repair($requisition, $label, $dryRun);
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

    private function repair(Requisition $requisition, string $label, bool $dryRun): void
    {
        $total = (int) $requisition->getAttribute('requisition_items_sum_total_price');
        $paymentInstruction = $requisition->paymentInstruction;
        $amount = $paymentInstruction?->amount;

        $totalIsStale = $requisition->total_amount !== $total;
        $amountIsStale = $paymentInstruction !== null && $amount !== $total;

        if (!$totalIsStale && !$amountIsStale) {
            return;
        }

        $approved = $requisition->approval_status === PRFApprovalStatus::APPROVED;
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

        if ($approved) {
            $this->line("{$label}: " . ($dryRun ? 'would rebuild' : 'rebuilding') . ' the approval sheet');

            if (!$dryRun) {
                GenerateApprovalExportJob::dispatch($requisition->id, notify: false);
            }
        }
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
