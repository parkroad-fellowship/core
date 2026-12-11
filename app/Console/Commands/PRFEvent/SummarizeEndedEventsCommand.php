<?php

namespace App\Console\Commands\PRFEvent;

use App\Console\Concerns\RunsForEachTenant;
use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Jobs\ReportSummary\CreateJob;
use App\Models\PRFEvent;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class SummarizeEndedEventsCommand extends Command
{
    use RunsForEachTenant;

    protected $signature = 'prf:events:summarize-ended';

    protected $description = 'Write the AI report of every event that ended yesterday';

    public function handle(): int
    {
        $this->forEachTenant(function (): void {
            PRFEvent::query()
                ->whereDate('end_date', today()->subDay())
                ->whereDoesntHave('reportSummaries', function (Builder $query): void {
                    $query->where('kind', PRFReportSummaryKind::EVENT_REPORT)->where(
                        'status',
                        PRFProcessingStatus::COMPLETED,
                    );
                })
                ->lazyById()
                ->each(function (PRFEvent $event): void {
                    CreateJob::dispatchSync([
                        'summarizable_type' => PRFMorphType::EVENT->value,
                        'summarizable_ulid' => $event->ulid,
                        'kind' => PRFReportSummaryKind::EVENT_REPORT->value,
                    ]);
                });
        });

        return $this->tenantExitCode();
    }
}
