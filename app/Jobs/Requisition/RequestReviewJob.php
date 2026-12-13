<?php

namespace App\Jobs\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Events\Requisition\RequisitionReviewRequested;
use App\Models\Member;
use App\Models\Requisition;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RequestReviewJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
        public array $data,
    ) {}

    public function handle(): void
    {
        $appointedApprover = Member::query()
            ->where([
                'ulid' => $this->data['appointed_approver_ulid'],
            ])
            ->firstOrFail();

        DB::transaction(function () use ($appointedApprover): void {
            // Locked so an approval cannot land between this check and the write.
            $requisition = Requisition::query()->where('ulid', $this->ulid)->lockForUpdate()->firstOrFail();

            // Sending an approved requisition back to review would unapprove it without reversing
            // its credit and cashbook lines. It has to be recalled first.
            if ($requisition->approval_status === PRFApprovalStatus::APPROVED) {
                throw ValidationException::withMessages([
                    'ulid' => 'Recall this approved requisition before requesting another review.',
                ]);
            }

            $requisition->update([
                'approval_status' => PRFApprovalStatus::UNDER_REVIEW,
                'review_requested_at' => now(),
                'appointed_approver_id' => $appointedApprover->id,
            ]);

            RequisitionReviewRequested::dispatch($requisition, $appointedApprover);
        });
    }
}
