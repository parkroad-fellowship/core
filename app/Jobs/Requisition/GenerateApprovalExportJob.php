<?php

namespace App\Jobs\Requisition;

use App\Exports\Requisition\Export;
use App\Helpers\Utils;
use App\Models\Requisition;
use App\Services\Finance\PayoutNotices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Tries;
use Maatwebsite\Excel\Facades\Excel;

#[Queue('long')]
#[Tries(3)]
class GenerateApprovalExportJob implements ShouldQueue
{
    use Queueable;

    // Not promoted: jobs queued before this property existed must still unserialise with it set.
    public bool $notify = true;

    public bool $paidAtApproval = false;

    public function __construct(
        public int $requisitionId,
        bool $notify = true,
        bool $paidAtApproval = false,
    ) {
        $this->notify = $notify;
        $this->paidAtApproval = $paidAtApproval;
    }

    public function handle(PayoutNotices $notices): void
    {
        $requisition = Requisition::query()->findOrFail($this->requisitionId);

        // Generate an excel sheet
        $fileName = Utils::generateRequisitionFileName(requisition: $requisition, type: 'approval', extension: '.xlsx');
        Excel::store(export: new Export(requisitionId: $requisition->id), filePath: $fileName);

        if (!$this->notify) {
            return;
        }

        if ($this->paidAtApproval) {
            $notices->paidOut($requisition, atApproval: true, fileName: $fileName);

            return;
        }

        $notices->approved($requisition, $fileName);
    }
}
