<?php

namespace App\Jobs\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFEntryType;
use App\Events\Requisition\RequisitionRecalled;
use App\Exceptions\InvalidStateTransition;
use App\Exceptions\RequisitionRecallAfterPayment;
use App\Models\AllocationEntry;
use App\Models\Member;
use App\Models\Requisition;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

class RecallJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
        public array $data,
        public int $actorUserId,
    ) {}

    public function handle(): void
    {
        DB::transaction(function () {
            // Locked so a payout cannot be recorded while it is being recalled.
            $requisition = Requisition::query()->where('ulid', $this->ulid)->lockForUpdate()->firstOrFail();

            $actor = Member::query()->where('user_id', $this->actorUserId)->firstOrFail();

            throw_if($requisition->isPaidOut(), RequisitionRecallAfterPayment::class);

            throw_if(
                $requisition->approval_status === PRFApprovalStatus::RECALLED,
                InvalidStateTransition::class,
                'This requisition has already been recalled.',
            );

            $this->reverseCredit($requisition, $actor);

            $formerApproverId = $requisition->approved_by;

            $requisition->update([
                'approval_status' => PRFApprovalStatus::RECALLED,
                'approval_notes' => $this->data['approval_notes'],
                'approved_by' => null,
                'approved_at' => null,
                'rejected_at' => null,
                'review_requested_at' => null,
                'payout_confirmed_due_at' => null,
            ]);

            RequisitionRecalled::dispatch($requisition, $formerApproverId);
        });
    }

    /**
     * Takes back what is still credited, with a DEBIT that keeps the history. A requisition under
     * review may have been approved and recalled before, so there is a CREDIT that is already
     * reversed: only the net is owed back, on whichever accounting event holds it.
     */
    private function reverseCredit(Requisition $requisition, Member $actor): void
    {
        $byEvent = AllocationEntry::query()
            ->where('requisition_id', $requisition->id)
            ->get()
            ->groupBy('accounting_event_id');

        foreach ($byEvent as $accountingEventId => $entries) {
            $owed =
                $entries->where('entry_type', PRFEntryType::CREDIT)->sum('amount')
                - $entries->where('entry_type', PRFEntryType::DEBIT)->sum('amount');

            if ($owed <= 0) {
                continue;
            }

            AllocationEntry::create([
                'accounting_event_id' => $accountingEventId,
                'requisition_id' => $requisition->id,
                'member_id' => $actor->id,
                'entry_type' => PRFEntryType::DEBIT,
                'amount' => $owed,
                'unit_cost' => $owed,
                'quantity' => 1,
                'charge' => 0,
                'narration' => 'Debit reversal for recalled requisition',
            ]);
        }
    }
}
