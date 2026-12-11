<?php

namespace App\Listeners\Mission;

use App\Enums\PRFMorphType;
use App\Enums\PRFReportSummaryKind;
use App\Events\Mission\MissionCancelled;
use App\Events\Mission\MissionPostponed;
use App\Events\Mission\MissionServiced;
use App\Jobs\ReportSummary\CreateJob;

class GenerateMissionExecutiveSummary
{
    public function handle(MissionServiced|MissionPostponed|MissionCancelled $event): void
    {
        CreateJob::dispatchSync([
            'summarizable_type' => PRFMorphType::MISSION->value,
            'summarizable_ulid' => $event->mission->ulid,
            'kind' => PRFReportSummaryKind::MISSION_EXECUTIVE->value,
        ]);
    }
}
