<?php

namespace App\Listeners\ReportSummary;

use App\Enums\PRFReportSummaryKind;
use App\Events\ReportSummary\ReportSummaryCompleted;
use App\Jobs\Mission\ApplyExecutiveSummaryJob;
use App\Models\Mission;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Copies a finished executive summary onto its mission, where it is read and edited.
 */
class ApplyMissionExecutiveSummary implements ShouldQueue
{
    public function handle(ReportSummaryCompleted $event): void
    {
        $summary = $event->reportSummary;
        $mission = $summary->summarizable;

        if ($summary->kind !== PRFReportSummaryKind::MISSION_EXECUTIVE || !$mission instanceof Mission) {
            return;
        }

        ApplyExecutiveSummaryJob::dispatchSync($mission, $summary);
    }
}
