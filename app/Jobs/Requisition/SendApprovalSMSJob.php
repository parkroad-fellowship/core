<?php

namespace App\Jobs\Requisition;

use App\Enums\PRFApprovalStatus;
use App\Jobs\SMS\SendSMSJob;
use App\Models\Requisition;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Queue;

/**
 * The "you will be told when it is paid" SMS, sent only if that is still true when it runs: the
 * requisition may have been recalled or paid out while this waited.
 */
#[Queue('high')]
class SendApprovalSMSJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Requisition $requisition,
        public string $phoneNumber,
        public string $message,
    ) {}

    public function handle(): void
    {
        // Restored from the database when the job was picked up.
        if ($this->requisition->approval_status !== PRFApprovalStatus::APPROVED || $this->requisition->isPaidOut()) {
            return;
        }

        SendSMSJob::dispatch($this->phoneNumber, $this->message, $this->requisition);
    }
}
