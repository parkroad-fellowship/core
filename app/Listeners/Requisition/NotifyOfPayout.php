<?php

namespace App\Listeners\Requisition;

use App\Events\Requisition\RequisitionPaidOut;
use App\Services\Finance\PayoutNotices;
use Illuminate\Contracts\Queue\ShouldQueue;

class NotifyOfPayout implements ShouldQueue
{
    public string $queue = 'high';

    public function __construct(
        private PayoutNotices $notices,
    ) {}

    public function handle(RequisitionPaidOut $event): void
    {
        // Paid while approving: the approval export sends the one "approved and paid" notice.
        if ($event->atApproval) {
            return;
        }

        $this->notices->paidOut($event->requisition);
    }
}
