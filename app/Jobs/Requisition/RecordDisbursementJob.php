<?php

namespace App\Jobs\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Events\Requisition\RequisitionPaidOut;
use App\Exceptions\RequisitionAlreadyPaidOut;
use App\Exceptions\RequisitionPaidOutsideLedger;
use App\Models\FinancialAccount;
use App\Models\Requisition;
use App\Services\Finance\Ledger;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordDisbursementJob
{
    use Dispatchable;

    /**
     * @param  array{financial_account_ulid: string, charge?: int, reference?: string, paid_on?: string}  $data
     */
    public function __construct(
        public string $ulid,
        public array $data = [],
        public ?int $recordedBy = null,
    ) {}

    /**
     * Books an approved requisition's payout in the cashbook. The row stays locked while it is
     * checked and posted, so it is paid out once and cannot be recalled in between.
     *
     * @throws ValidationException
     * @throws RequisitionAlreadyPaidOut
     * @throws RequisitionPaidOutsideLedger
     */
    public function handle(Ledger $ledger): Requisition
    {
        if (blank($this->data['financial_account_ulid'] ?? null)) {
            throw ValidationException::withMessages([
                'financial_account_ulid' => 'Choose the account it was paid from.',
            ]);
        }

        return DB::transaction(function () use ($ledger): Requisition {
            $requisition = Requisition::query()->where('ulid', $this->ulid)->lockForUpdate()->firstOrFail();

            if ($requisition->approval_status !== PRFApprovalStatus::APPROVED) {
                throw ValidationException::withMessages([
                    'ulid' => 'Only approved requisitions can be paid out.',
                ]);
            }

            throw_if($requisition->ledgerEntries()->exists(), RequisitionAlreadyPaidOut::class);

            throw_if($requisition->paid_outside_ledger_at !== null, RequisitionPaidOutsideLedger::class);

            $lines = $ledger->postDisbursement(
                requisition: $requisition,
                account: FinancialAccount::query()->where('ulid', $this->data['financial_account_ulid'])->firstOrFail(),
                charge: (int) ($this->data['charge'] ?? 0),
                reference: $this->data['reference'] ?? null,
                paidOn: filled($this->data['paid_on'] ?? null) ? Carbon::parse($this->data['paid_on']) : null,
                recordedBy: $this->recordedBy,
            );

            if ($lines['isNewPayout']) {
                RequisitionPaidOut::dispatch($requisition);
            }

            return $requisition;
        });
    }
}
