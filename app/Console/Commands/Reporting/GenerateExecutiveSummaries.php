<?php

namespace App\Console\Commands\Reporting;

use App\Console\Concerns\RunsForEachTenant;
use App\Enums\PRFMissionStatus;
use App\Enums\PRFMorphType;
use App\Enums\PRFReportSummaryKind;
use App\Jobs\ReportSummary\CreateJob;
use App\Models\Mission;
use Illuminate\Console\Command;

class GenerateExecutiveSummaries extends Command
{
    use RunsForEachTenant;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'prf:missions:generate-executive-summaries';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Write executive summaries for past missions, in every tenant';

    public function handle(): int
    {
        $this->forEachTenant(function (): void {
            Mission::query()
                ->whereIn('status', [
                    PRFMissionStatus::SERVICED,
                    PRFMissionStatus::CANCELLED,
                    PRFMissionStatus::POSTPONED,
                ])
                ->orderBy('start_date')
                ->lazyById()
                ->each(function (Mission $mission): void {
                    CreateJob::dispatchSync([
                        'summarizable_type' => PRFMorphType::MISSION->value,
                        'summarizable_ulid' => $mission->ulid,
                        'kind' => PRFReportSummaryKind::MISSION_EXECUTIVE->value,
                    ]);
                });
        });

        return $this->tenantExitCode();
    }
}
