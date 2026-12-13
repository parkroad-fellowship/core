<?php

namespace App\Console\Commands\Reporting;

use App\Console\Concerns\RunsForEachTenant;
use App\Jobs\Mission\GenerateWeatherRecommendationsJob;
use App\Models\Mission;
use App\Models\PRFEvent;
use Illuminate\Console\Command;

class GenerateWeatherRecommendations extends Command
{
    use RunsForEachTenant;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'prf:reports:generate-weather-recommendations';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->forEachTenant(fn() => $this->queueRecommendations());

        return $this->tenantExitCode();
    }

    private function queueRecommendations(): void
    {
        $delayInSeconds = 0;

        Mission::chunkById(10, function ($missions) use (&$delayInSeconds) {
            foreach ($missions as $mission) {
                GenerateWeatherRecommendationsJob::dispatch($mission)->delay(now()->addSeconds($delayInSeconds));

                $delayInSeconds += 62; // Increase delay for next job
            }
        });

        PRFEvent::chunkById(20, function ($prfEvents) use (&$delayInSeconds) {
            foreach ($prfEvents as $prfEvent) {
                \App\Jobs\PRFEvent\GenerateWeatherRecommendationsJob::dispatch($prfEvent)->delay(now()->addSeconds(
                    $delayInSeconds,
                ));

                $delayInSeconds += 62; // Increase delay for next job
            }
        });
    }
}
