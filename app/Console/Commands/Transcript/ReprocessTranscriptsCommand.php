<?php

namespace App\Console\Commands\Transcript;

use App\Console\Concerns\RunsForEachTenant;
use App\Enums\PRFTranscriptionStatus;
use App\Jobs\Transcript\ReformatTranscriptJob;
use App\Jobs\Transcript\SubmitTranscriptionJob;
use App\Models\Tenant;
use App\Models\Transcript;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

class ReprocessTranscriptsCommand extends Command
{
    use RunsForEachTenant;

    protected $signature = 'prf:transcripts:reprocess
        {--transcript=* : Only these transcript ULIDs}
        {--all : Include transcripts already in the new format}
        {--reformat : Only lay out stored phrases again, without sending audio to Azure}
        {--dry-run : Count what would be queued}';

    protected $description = 'Transcribe existing recordings again, keeping each transcript and its links';

    public function handle(): int
    {
        $ulids = (array) $this->option('transcript');
        $dryRun = (bool) $this->option('dry-run');
        // A transcript that was never submitted through this pipeline is in the old format.
        $oldFormatOnly = $ulids === [] && !$this->option('all');

        if ($this->option('reformat')) {
            return $this->reformat($ulids, $dryRun);
        }

        $this->forEachTenant(function (Tenant $tenant) use ($ulids, $dryRun, $oldFormatOnly): void {
            $queued = 0;
            $skipped = 0;

            Transcript::query()
                ->when($ulids !== [], fn(Builder $query) => $query->whereIn('ulid', $ulids))
                ->when($oldFormatOnly, fn(Builder $query) => $query->whereNull('submitted_at'))
                ->with('media')
                ->lazyById()
                ->each(function (Transcript $transcript) use ($dryRun, &$queued, &$skipped): void {
                    $media = $transcript->media;

                    if ($media === null || !Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
                        $skipped++;

                        return;
                    }

                    if (!$dryRun) {
                        SubmitTranscriptionJob::dispatch($transcript);
                    }

                    $queued++;
                });

            $outcome = $dryRun ? 'to queue' : 'queued';

            $this->line("{$tenant->id}: {$queued} {$outcome}, {$skipped} skipped (audio missing)");
        });

        return $this->tenantExitCode();
    }

    /**
     * @param  array<array-key, mixed>  $ulids
     */
    private function reformat(array $ulids, bool $dryRun): int
    {
        $this->forEachTenant(function (Tenant $tenant) use ($ulids, $dryRun): void {
            $queued = 0;

            Transcript::query()
                ->when($ulids !== [], fn(Builder $query) => $query->whereIn('ulid', $ulids))
                ->where('status', PRFTranscriptionStatus::SUCCEEDED)
                ->whereNotNull('phrases')
                ->lazyById()
                ->each(function (Transcript $transcript) use ($dryRun, &$queued): void {
                    if (!$dryRun) {
                        ReformatTranscriptJob::dispatch($transcript);
                    }

                    $queued++;
                });

            $outcome = $dryRun ? 'to queue' : 'queued';

            $this->line("{$tenant->id}: {$queued} {$outcome} for reformatting");
        });

        return $this->tenantExitCode();
    }
}
