<?php

namespace App\Events\Requisition;

use App\Models\Requisition;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A payout was booked in the cashbook for the first time. `atApproval` is true when the approver
 * booked it while approving, so one message can say both.
 */
class RequisitionPaidOut implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public Requisition $requisition,
        public bool $atApproval = false,
    ) {}
}
