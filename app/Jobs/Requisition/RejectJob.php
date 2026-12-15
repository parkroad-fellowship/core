<?php

namespace App\Jobs\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Events\Requisition\RequisitionRejected;
use App\Models\Member;
use App\Models\Requisition;
use App\Models\User;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RejectJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
        public array $data,
        public int $rejectorUserId,
    ) {}

    /**
     * The row stays locked while the status is checked, so an approval cannot land in between and be
     * flipped to rejected with its credit and cashbook lines still in place.
     *
     * @throws ValidationException
     */
    public function handle(): Requisition
    {
        // Read before the transaction, so the locked row below is the first thing it sees.
        $rejector = Member::query()->where('user_id', $this->rejectorUserId)->firstOrFail();

        $user = User::query()->findOrFail($this->rejectorUserId);

        return DB::transaction(function () use ($rejector, $user): Requisition {
            $requisition = Requisition::query()->where('ulid', $this->ulid)->lockForUpdate()->firstOrFail();

            // Checked on the locked row: the approver may have changed since the request was validated.
            if (!$requisition->canBeRejectedBy($user)) {
                throw ValidationException::withMessages([
                    'ulid' => 'Only the appointed approver can reject this requisition.',
                ]);
            }

            if ($requisition->approval_status === PRFApprovalStatus::APPROVED) {
                throw ValidationException::withMessages([
                    'ulid' => 'Recall this approved requisition before rejecting it.',
                ]);
            }

            if ($requisition->approval_status === PRFApprovalStatus::REJECTED) {
                throw ValidationException::withMessages([
                    'ulid' => 'You cannot reject an already rejected requisition.',
                ]);
            }

            $requisition->update([
                'approval_status' => PRFApprovalStatus::REJECTED,
                'approval_notes' => $this->data['approval_notes'],
                'approved_by' => $rejector->id,
                'rejected_at' => now(),
            ]);

            RequisitionRejected::dispatch($requisition);

            return $requisition;
        });
    }
}
