<?php

namespace App\Http\Resources\MoneyToComeBack;

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFEntryType;
use App\Models\AccountingEvent;
use App\Models\AllocationEntry;
use App\Models\Member;
use App\Models\Requisition;
use App\Services\Finance\AccountabilityRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * One mission or activity with money still to come back. Wraps an AccountabilityRow whose event
 * has `allocationEntries.member`, `refunds` and `requisitions.member` loaded.
 *
 * @property AccountabilityRow $resource
 */
class Resource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            'entity' => 'money-to-come-back',

            'accounting_event' => new \App\Http\Resources\AccountingEvent\Resource($this->accountingEvent()),
            'name' => $row->event->name,
            'date' => $row->event->due_date?->toDateString(),
            'members' => $this
                ->members()
                ->map(fn(Member $member) => ['ulid' => $member->ulid, 'full_name' => $member->full_name])
                ->values(),
            'paid_out' => $row->disbursed,
            'spent' => $row->totalExpenses(),
            'cash_from_patrons' => $row->tokens,
            'refunded' => $row->refunded,
            'refund_charges' => $row->refundCharges,
            'still_to_come' => $row->balance(),
        ];
    }

    /**
     * The event without the loaded entries and refunds, which would add its own accountability and
     * refund blocks. The money entries stay, so its totals need no query per row.
     */
    private function accountingEvent(): AccountingEvent
    {
        $event = $this->resource->event;

        return $event->withoutRelations()->setRelation('moneyEntries', $event->moneyEntries);
    }

    /**
     * Who the money went to, who was handed cash and who recorded spending. The credit entry of a
     * requisition names its approver, so the requester is read from the requisition; a credit
     * without one names whoever was given the money.
     *
     * @return Collection<int, Member>
     */
    private function members(): Collection
    {
        $event = $this->resource->event;

        $requesters = $event
            ->requisitions
            ->where('approval_status', PRFApprovalStatus::APPROVED)
            ->map(fn(Requisition $requisition) => $requisition->member);

        $onEntries = $event
            ->allocationEntries
            ->filter(
                fn(AllocationEntry $entry) => (
                    $entry->is_token_of_appreciation
                    || $entry->entry_type === PRFEntryType::CREDIT
                    && $entry->requisition_id === null
                    || $entry->entry_type === PRFEntryType::DEBIT
                    && $entry->expense_category_id !== null
                ),
            )
            ->map(fn(AllocationEntry $entry) => $entry->member);

        return collect([...$requesters->all(), ...$onEntries->all()])->filter()->unique('id');
    }
}
