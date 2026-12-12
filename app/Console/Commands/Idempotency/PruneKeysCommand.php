<?php

namespace App\Console\Commands\Idempotency;

use App\Console\Concerns\RunsForEachTenant;
use App\Models\IdempotencyKey;
use Illuminate\Console\Command;

class PruneKeysCommand extends Command
{
    use RunsForEachTenant;

    protected $signature = 'prf:idempotency:prune';

    protected $description = 'Delete stored idempotency keys older than 7 days';

    public function handle(): int
    {
        // Disabled tenants are pruned too: their stored responses still expire.
        $this->forEachTenant(function (): void {
            IdempotencyKey::query()->where('created_at', '<', now()->subDays(IdempotencyKey::RETENTION_DAYS))->delete();
        }, activeOnly: false);

        $this->info('Pruned old idempotency keys.');

        return $this->tenantExitCode();
    }
}
