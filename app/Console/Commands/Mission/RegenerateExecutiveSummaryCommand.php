<?php

namespace App\Console\Commands\Mission;

use App\Console\Concerns\RunsForEachTenant;
use App\Enums\PRFMorphType;
use App\Enums\PRFReportSummaryKind;
use App\Jobs\ReportSummary\CreateJob;
use App\Models\Mission;
use Illuminate\Console\Command;

class RegenerateExecutiveSummaryCommand extends Command
{
    use RunsForEachTenant;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'prf:missions:regenerate-executive-summary';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Regenerate executive summaries for all missions';

    public function handle(): int
    {
        $this->forEachTenant(function (): void {
            Mission::query()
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
