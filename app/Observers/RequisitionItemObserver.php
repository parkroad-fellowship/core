<?php

namespace App\Observers;

use App\Enums\PRFRequisitionItemKind;
use App\Models\Requisition;
use App\Models\RequisitionItem;

class RequisitionItemObserver
{
    public function saving(RequisitionItem $requisitionItem): void
    {
        $requisitionItem->total_price = $requisitionItem->unit_price * $requisitionItem->quantity;
    }

    /**
     * Handle the RequisitionItem "created" event.
     */
    public function created(RequisitionItem $requisitionItem): void
    {
        $this->recalculateTotalAmount($requisitionItem->requisition_id);
    }

    /**
     * Handle the RequisitionItem "updated" event.
     */
    public function updated(RequisitionItem $requisitionItem): void
    {
        $this->recalculateTotalAmount($requisitionItem->requisition_id);

        // An item moved to another requisition also changes the one it left.
        if ($requisitionItem->wasChanged('requisition_id')) {
            $this->recalculateTotalAmount($requisitionItem->getOriginal('requisition_id'));
        }
    }

    /**
     * Handle the RequisitionItem "deleted" event.
     */
    public function deleted(RequisitionItem $requisitionItem): void
    {
        $this->recalculateTotalAmount($requisitionItem->requisition_id);

        // Removing the suggested charge, from any screen, says no to it, so it is not offered again.
        if ($requisitionItem->kind === PRFRequisitionItemKind::TRANSACTION_CHARGE) {
            Requisition::query()
                ->withTrashed()
                ->find($requisitionItem->requisition_id)
                ?->update(['charge_suggestion_discarded_at' => now()]);
        }
    }

    /**
     * Handle the RequisitionItem "restored" event.
     */
    public function restored(RequisitionItem $requisitionItem): void
    {
        $this->recalculateTotalAmount($requisitionItem->requisition_id);
    }

    /**
     * Handle the RequisitionItem "force deleted" event.
     */
    public function forceDeleted(RequisitionItem $requisitionItem): void
    {
        $this->recalculateTotalAmount($requisitionItem->requisition_id);
    }

    private function recalculateTotalAmount(int $requisitionId): void
    {
        Requisition::query()->withTrashed()->find($requisitionId)?->recalculateTotal();
    }
}
