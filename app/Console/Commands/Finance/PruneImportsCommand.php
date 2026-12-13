<?php

namespace App\Console\Commands\Finance;

use App\Console\Concerns\RunsForEachTenant;
use App\Enums\PRFProcessingStatus;
use App\Models\LedgerImport;
use Illuminate\Console\Command;

/**
 * Fails uploads that were never started (24h) and imports that never finished (6h), deleting their
 * files and telling the uploader, so no workbook sits on disk or blocks the treasurer's list.
 */
class PruneImportsCommand extends Command
{
    use RunsForEachTenant;

    protected $signature = 'prf:finance:prune-imports';

    protected $description = 'Fail stale workbook imports and delete their uploads';

    public function handle(): int
    {
        $this->forEachTenant(function (): void {
            LedgerImport::query()
                ->where('status', PRFProcessingStatus::PENDING)
                ->where('created_at', '<', now()->subDay())
                ->get()
                ->each(
                    fn(LedgerImport $import) => $import->abandon(
                        'The upload expired: the import was not started within 24 hours. Upload the workbook again.',
                    ),
                );

            // Counted from when the import was started (its last update), not from the upload.
            LedgerImport::query()
                ->where('status', PRFProcessingStatus::PROCESSING)
                ->where('updated_at', '<', now()->subHours(6))
                ->get()
                ->each(
                    fn(LedgerImport $import) => $import->abandon(
                        'The import did not finish within 6 hours and was stopped. Upload the workbook again; rows already posted are never duplicated.',
                    ),
                );

            // Files no live import points at.
            $disk = LedgerImport::disk();
            $cutoff = now()->subDay()->timestamp;
            $live = LedgerImport::query()
                ->whereIn('status', [PRFProcessingStatus::PENDING, PRFProcessingStatus::PROCESSING])
                ->pluck('file_path')
                ->filter()
                ->all();

            foreach ($disk->allFiles(LedgerImport::directory()) as $file) {
                if ($disk->lastModified($file) < $cutoff && !in_array($file, $live, true)) {
                    $disk->delete($file);
                }
            }
        });

        $this->info('Pruned stale workbook imports.');

        return $this->tenantExitCode();
    }
}
