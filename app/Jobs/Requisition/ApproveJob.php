<?php

namespace App\Jobs\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFEntryType;
use App\Events\Requisition\RequisitionApproved;
use App\Events\Requisition\RequisitionPaidOut;
use App\Exceptions\RequisitionAlreadyPaidOut;
use App\Exceptions\RequisitionPaidOutsideLedger;
use App\Exceptions\RequisitionTotalChanged;
use App\Models\AllocationEntry;
use App\Models\FinancialAccount;
use App\Models\Member;
use App\Models\Requisition;
use App\Services\Finance\Ledger;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApproveJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
        /** @var array{expected_total?: int, approval_notes?: string, financial_account_ulid?: string, charge?: int, reference?: string, paid_on?: string} */
        public array $data,
        public int $approverUserId,
    ) {}

    /**
     * Approves the requisition and credits its accounting event. When the treasurer says which
     * account paid it out, the disbursement is also booked in the cashbook.
     *
     * The row stays locked while the status and total are checked, so two approvals credit once
     * and no item can change the total in between.
     *
     * @throws ValidationException
     * @throws RequisitionTotalChanged
     * @throws RequisitionAlreadyPaidOut
     */
    public function handle(Ledger $ledger): Requisition
    {
        // Read before the transaction, so the locked row below is the first thing it sees.
        $approver = Member::query()->where('user_id', $this->approverUserId)->firstOrFail();

        return DB::transaction(function () use ($ledger, $approver): Requisition {
            $requisition = Requisition::query()->where('ulid', $this->ulid)->lockForUpdate()->firstOrFail();

            if ($requisition->approval_status === PRFApprovalStatus::APPROVED) {
                throw ValidationException::withMessages([
                    'ulid' => 'You cannot approve an already approved requisition.',
                ]);
            }

            // A rejection may have landed after the approval was validated.
            if ($requisition->approval_status === PRFApprovalStatus::REJECTED) {
                throw ValidationException::withMessages([
                    'ulid' => 'You cannot approve an already rejected requisition.',
                ]);
            }

            // The requester may still be changing it.
            if ($requisition->approval_status === PRFApprovalStatus::RECALLED) {
                throw ValidationException::withMessages([
                    'ulid' => 'This requisition was recalled. It has to be sent for approval again first.',
                ]);
            }

            // Checked again on the locked row, as the approver may have been changed since the request
            // was validated. Only the API sends the expected total.
            if (
                array_key_exists('expected_total', $this->data)
                && $requisition->appointed_approver_id !== $approver->id
            ) {
                throw ValidationException::withMessages([
                    'ulid' => 'Only the appointed approver can approve this requisition.',
                ]);
            }

            // The API requires it; the admin panel confirms the total in its own dialog.
            if (
                array_key_exists('expected_total', $this->data)
                && (int) $this->data['expected_total'] !== $requisition->total_amount
            ) {
                throw new RequisitionTotalChanged($requisition->total_amount);
            }

            // A line left in the cashbook would be kept as it is, whatever account was chosen.
            throw_if(
                filled($this->data['financial_account_ulid'] ?? null) && $requisition->ledgerEntries()->exists(),
                RequisitionAlreadyPaidOut::class,
            );

            // A rejected requisition keeps its mark, and must not be paid a second time.
            throw_if(
                filled($this->data['financial_account_ulid'] ?? null) && $requisition->paid_outside_ledger_at !== null,
                RequisitionPaidOutsideLedger::class,
            );

            $requisition->update([
                'approval_status' => PRFApprovalStatus::APPROVED,
                'approval_notes' => $this->data['approval_notes'] ?? null,
                'approved_by' => $approver->id,
                'approved_at' => now(),
                // A new approval starts over: it and its payout each get their own notice.
                'approval_notified_at' => null,
                'paid_out_notified_at' => null,
            ]);

            AllocationEntry::create([
                'accounting_event_id' => $requisition->accounting_event_id,
                'requisition_id' => $requisition->id,
                'member_id' => $approver->id,
                'entry_type' => PRFEntryType::CREDIT,
                'amount' => $requisition->total_amount,
                'unit_cost' => $requisition->total_amount,
                'quantity' => 1,
                'charge' => 0,
                'narration' => 'Credit for approved requisition',
            ]);

            $paidNow = false;

            if (filled($this->data['financial_account_ulid'] ?? null)) {
                $lines = $ledger->postDisbursement(
                    requisition: $requisition,
                    account: FinancialAccount::query()
                        ->where('ulid', $this->data['financial_account_ulid'])
                        ->firstOrFail(),
                    charge: (int) ($this->data['charge'] ?? 0),
                    reference: $this->data['reference'] ?? null,
                    paidOn: filled($this->data['paid_on'] ?? null) ? Carbon::parse($this->data['paid_on']) : null,
                    recordedBy: $this->approverUserId,
                );

                $paidNow = $lines['isNewPayout'];

                if ($paidNow) {
                    RequisitionPaidOut::dispatch($requisition, true);
                }
            }

            RequisitionApproved::dispatch($requisition, $paidNow);

            return $requisition;
        });
    }
}
