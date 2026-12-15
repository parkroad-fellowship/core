<?php

namespace App\Services\Finance;

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFRequisitionItemKind;
use App\Helpers\Utils;
use App\Models\Requisition;
use App\Models\RequisitionItem;

/**
 * A buffer for the person spending the money: each normal item is treated as one M-PESA
 * transaction of its total price, and the fees are added up. The API only suggests it.
 */
class TransactionChargeSuggestion
{
    /**
     * Null when there is nothing to suggest: a requisition under review, approved or zero,, or no item with a fee.
     */
    public function for(Requisition $requisition): ?int
    {
        // One waiting for approval is left as it is until it comes back for editing.
        $closed = [PRFApprovalStatus::UNDER_REVIEW, PRFApprovalStatus::APPROVED, PRFApprovalStatus::GHOST];

        if (in_array($requisition->approval_status, $closed, true)) {
            return null;
        }

        $amount = (int) $requisition
            ->requisitionItems
            ->where('kind', PRFRequisitionItemKind::NORMAL)
            ->sum(fn(RequisitionItem $item): int => Utils::estimateTransferCharge((int) $item->total_price));

        return $amount > 0 ? $amount : null;
    }

    /**
     * @return array{amount: int|null, item_ulid: string|null, item_amount: int|null, discarded_at: mixed}
     */
    public function summary(Requisition $requisition): array
    {
        $chargeItem = $requisition->requisitionItems->firstWhere('kind', PRFRequisitionItemKind::TRANSACTION_CHARGE);

        return [
            'amount' => $this->for($requisition),
            'item_ulid' => $chargeItem?->ulid,
            'item_amount' => $chargeItem?->total_price,
            'discarded_at' => $requisition->charge_suggestion_discarded_at,
        ];
    }
}
