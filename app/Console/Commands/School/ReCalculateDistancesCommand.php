<?php

namespace App\Console\Commands\School;

use App\Console\Concerns\RunsForEachTenant;
use App\Jobs\School\CalculateRouteJob;
use App\Models\School;
use Illuminate\Console\Command;

class ReCalculateDistancesCommand extends Command
{
    use RunsForEachTenant;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'prf:schools:recalculate-distances';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Recalculate distances for all schools in the database';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->forEachTenant(fn() => $this->recalculate());

        return $this->tenantExitCode();
    }

    private function recalculate(): void
    {
        $this->info('Recalculating distances for all schools in the database...');

        School::query()->chunk(30, function ($schools) {
            foreach ($schools as $school) {
                CalculateRouteJob::dispatch($school);
            }
        });

        $this->info('Done!');
    }
}
