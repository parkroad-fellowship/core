<?php

namespace App\Jobs\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFEntryType;
use App\Events\Requisition\RequisitionRecalled;
use App\Exceptions\RequisitionRecallNeedsCashbook;
use App\Models\AllocationEntry;
use App\Models\LedgerEntry;
use App\Models\Member;
use App\Models\Requisition;
use App\Models\User;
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

            // Marked as paid before the cashbook is as paid as a line: recalling it lets it be paid again.
            throw_if(
                ($requisition->paid_outside_ledger_at !== null || $requisition->ledgerEntries()->exists())
                && !User::query()->findOrFail($this->actorUserId)->can(LedgerEntry::permission('delete')),
                RequisitionRecallNeedsCashbook::class,
            );

            // Create a reversing DEBIT entry to cancel out the original CREDIT,
            // preserving the full audit trail instead of deleting history.
            $creditEntry = AllocationEntry::query()
                ->where([
                    'accounting_event_id' => $requisition->accounting_event_id,
                    'requisition_id' => $requisition->id,
                    'entry_type' => PRFEntryType::CREDIT,
                ])
                ->first();

            if ($creditEntry) {
                AllocationEntry::create([
                    'accounting_event_id' => $requisition->accounting_event_id,
                    'requisition_id' => $requisition->id,
                    'member_id' => $actor->id,
                    'entry_type' => PRFEntryType::DEBIT,
                    'amount' => $creditEntry->amount,
                    'unit_cost' => $creditEntry->unit_cost,
                    'quantity' => $creditEntry->quantity,
                    'charge' => $creditEntry->charge,
                    'narration' => 'Debit reversal for recalled requisition',
                ]);
            }

            // The payout leaves the cashbook with the approval. Recording it again restores a match.
            $requisition
                ->ledgerEntries()
                ->where('source_key', 'like', "requisition:{$requisition->id}:%")
                ->get()
                ->each->delete();

            $formerApproverId = $requisition->approved_by;

            $requisition->update([
                'approval_status' => PRFApprovalStatus::RECALLED,
                'approval_notes' => $this->data['approval_notes'],
                'approved_by' => null,
                'approved_at' => null,
                'rejected_at' => null,
                'review_requested_at' => null,
                'paid_outside_ledger_at' => null,
                'payout_confirmed_due_at' => null,
            ]);

            RequisitionRecalled::dispatch($requisition, $formerApproverId);
        });
    }
}
