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
        // Sent by the API only. The admin panel just re-sends to the appointed approver.
        public ?int $requestedByUserId = null,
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

            // Checked on the locked row: a reminder to yourself must not turn into an appointment
            // because the requester changed the approver in the meantime.
            if (
                $this->requestedByUserId !== null
                && $appointedApprover->user_id === $this->requestedByUserId
                && $requisition->appointed_approver_id !== $appointedApprover->id
            ) {
                throw ValidationException::withMessages([
                    'appointed_approver_ulid' => 'You cannot appoint yourself as the approver.',
                ]);
            }

            // Rechecked on the locked row: a reminder sent to a stale approver must not undo the
            // requester's newer choice. The admin panel only ever sends reminders.
            $changesApprover =
                $requisition->appointed_approver_id !== null
                && $requisition->appointed_approver_id !== $appointedApprover->id;

            if (
                $changesApprover
                && ($this->requestedByUserId === null || $requisition->member?->user_id !== $this->requestedByUserId)
            ) {
                throw ValidationException::withMessages([
                    'appointed_approver_ulid' => 'Only the requester can change the appointed approver.',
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
