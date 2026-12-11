<?php

namespace App\Events\ReportSummary;

use App\Models\ReportSummary;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * The AI finished writing a summary.
 */
class ReportSummaryCompleted implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public ReportSummary $reportSummary,
    ) {}
}
