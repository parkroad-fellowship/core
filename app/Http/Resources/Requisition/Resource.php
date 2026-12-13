<?php

namespace App\Http\Resources\Requisition;

use App\Services\Finance\TransactionChargeSuggestion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class Resource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'entity' => 'requisition',

            'ulid' => $this->ulid,

            'requisition_date' => $this->requisition_date,
            'responsible_desk' => $this->responsible_desk,
            'approval_status' => $this->approval_status,
            'approval_notes' => $this->approval_notes,
            'remarks' => $this->remarks,
            'total_amount' => $this->total_amount,
            // Worked out from the items, so only reported when they are loaded.
            'charge_suggestion' => $this->whenLoaded('requisitionItems', fn() => app(
                TransactionChargeSuggestion::class,
            )->summary($this->resource)),
            'approved_at' => $this->approved_at,
            // Paid before the cashbook began: there is no payout line, and none is due.
            'paid_outside_ledger_at' => $this->paid_outside_ledger_at,
            'rejected_at' => $this->rejected_at,
            // Null until paid out. Left out where the payout is not loaded (nested requisitions).
            'paid_out_at' => $this->whenLoaded('payout', fn() => $this->payout->transacted_on->toDateString()),
            'paid_out_from' => $this->whenLoaded('payout', fn() => $this->payout->financialAccount?->name),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,

            'member' => new \App\Http\Resources\Member\Resource($this->whenLoaded('member')),
            'appointed_approver' => new \App\Http\Resources\Member\Resource($this->whenLoaded('appointedApprover')),
            'approved_by' => new \App\Http\Resources\Member\Resource($this->whenLoaded('approvedBy')),
            'accounting_event' => new \App\Http\Resources\AccountingEvent\Resource($this->whenLoaded(
                'accountingEvent',
            )),
            'requisition_items' => \App\Http\Resources\RequisitionItem\Resource::collection($this->whenLoaded(
                'requisitionItems',
            )),
            'payment_instruction' => new \App\Http\Resources\PaymentInstruction\Resource($this->whenLoaded(
                'paymentInstruction',
            )),
        ];
    }
}
