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

            $account = FinancialAccount::query()->where('ulid', $this->data['financial_account_ulid'])->firstOrFail();

            // A payout removed during this approval, of this amount from this account, comes back as it
            // was. What is not given is taken from it; a different charge, reference or date replaces it.
            $removed = $requisition->removedPayout($account->id);
            $was = $removed === null ? [] : $requisition->removedPayoutValues($removed);
            $charge = (int) (array_key_exists('charge', $this->data) ? $this->data['charge'] : $was['charge'] ?? 0);
            $reference = array_key_exists('reference', $this->data)
                ? $this->data['reference']
                : $was['reference'] ?? null;
            $date = filled($this->data['paid_on'] ?? null) ? $this->data['paid_on'] : $was['paid_on'] ?? null;
            $paidOn = $date === null ? null : Carbon::parse($date);

            if (
                $removed !== null
                && $charge === ($was['charge'] ?? null)
                && $reference === $removed->reference
                && $paidOn !== null
                && $paidOn->isSameDay($removed->transacted_on)
            ) {
                $removed->restore();
            } else {
                $ledger->postDisbursement(
                    requisition: $requisition,
                    account: $account,
                    charge: $charge,
                    reference: $reference,
                    paidOn: $paidOn,
                    recordedBy: $this->recordedBy,
                );
            }

            // Until this approval's payout notice is claimed; the claim stops a second one.
            if ($requisition->paid_out_notified_at === null) {
                RequisitionPaidOut::dispatch($requisition);
            }

            return $requisition;
        });
    }
}
