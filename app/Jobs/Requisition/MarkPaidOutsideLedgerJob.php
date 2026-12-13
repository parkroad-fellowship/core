<?php

namespace App\Jobs\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Exceptions\RequisitionAlreadyPaidOut;
use App\Models\Requisition;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MarkPaidOutsideLedgerJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
    ) {}

    /**
     * Notes that a requisition was paid before the cashbook, so it stops awaiting payout. Posts
     * nothing: the money is already in the imported history.
     *
     * @throws ValidationException
     * @throws RequisitionAlreadyPaidOut
     */
    public function handle(): Requisition
    {
        return DB::transaction(function (): Requisition {
            $requisition = Requisition::query()->where('ulid', $this->ulid)->lockForUpdate()->firstOrFail();

            if ($requisition->approval_status !== PRFApprovalStatus::APPROVED) {
                throw ValidationException::withMessages([
                    'ulid' => 'Only approved requisitions can be marked as paid.',
                ]);
            }

            throw_if($requisition->ledgerEntries()->exists(), RequisitionAlreadyPaidOut::class);

            $requisition->update([
                'paid_outside_ledger_at' => $requisition->paid_outside_ledger_at ?? now(),
                'payout_confirmed_due_at' => null,
            ]);

            return $requisition;
        });
    }
}
