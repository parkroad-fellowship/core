<?php

namespace App\Jobs\Mission;

use App\Models\Mission;
use App\Models\ReportSummary;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Writes quietly: the text is derived, so no observer or domain event should react to it.
 */
class ApplyExecutiveSummaryJob
{
    use Dispatchable;

    public function __construct(
        public Mission $mission,
        public ReportSummary $summary,
    ) {}

    public function handle(): Mission
    {
        $this->mission->updateQuietly(['executive_summary' => $this->summary->content]);

        return $this->mission;
    }
}
