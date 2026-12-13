<?php

namespace App\Observers;

use App\Models\LedgerEntry;
use App\Models\Pledge;
use App\Models\PledgeInstallment;

/**
 * Advances a pledge's due-date cadence whenever a follow-through installment
 * is recorded. This is the single source for due-date advancement so it works
 * for the Treasurer's Filament recording, the API job, and auto-reconciliation
 * alike.
 *
 * An instalment also owns its cashbook line, so the two are removed and restored together.
 */
class PledgeInstallmentObserver
{
    public function created(PledgeInstallment $installment): void
    {
        $pledge = Pledge::query()->whereKey($installment->pledge_id)->first();

        if ($pledge) {
            $pledge->advanceDueDate($installment->fulfilled_on);
        }
    }

    /**
     * Before the row goes: a force delete clears the line's link to it.
     */
    public function deleting(PledgeInstallment $installment): void
    {
        LedgerEntry::query()
            ->where('pledge_installment_id', $installment->id)
            ->get()
            ->each(fn(LedgerEntry $entry) => $entry->delete());
    }

    public function restored(PledgeInstallment $installment): void
    {
        LedgerEntry::onlyTrashed()
            ->where('pledge_installment_id', $installment->id)
            ->get()
            ->each(fn(LedgerEntry $entry) => $entry->restore());
    }
}
