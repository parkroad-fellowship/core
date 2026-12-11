<?php

namespace App\Jobs\Mission;

use App\AI\Prompts\WeatherRecommendationsPrompt;
use App\Contracts\Services\AIServiceInterface;
use App\Enums\PRFMorphType;
use App\Jobs\Middleware\SkipWhenIntegrationMissing;
use App\Models\Mission;
use App\Models\WeatherForecast;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

#[Queue('long')]
// Releases while AI is paused count as attempts; only thrown errors are capped at 3.
#[Tries(30)]
#[MaxExceptions(3)]
class GenerateWeatherRecommendationsJob implements ShouldQueue
{
    use Queueable;

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new SkipWhenIntegrationMissing()];
    }

    public function __construct(
        public Mission $mission,
    ) {}

    public function handle(AIServiceInterface $ai): void
    {
        $mission = $this->mission;

        $forecasts = WeatherForecast::query()->where([
            'weather_forecastable_id' => $mission->id,
            'weather_forecastable_type' => PRFMorphType::MISSION,
        ])->get();

        if (!$forecasts->count()) {
            Log::error('Weather forecast not found for mission', ['mission_id' => $mission->id]);

            return;
        }

        $daily = $ai->structured(WeatherRecommendationsPrompt::daily($mission, $forecasts));
        $days = is_array($daily['days'] ?? null) ? $daily['days'] : [];

        // Save the daily recommendations
        collect($days)->each(function ($recommendation) use ($forecasts) {
            if (!is_array($recommendation) || !is_string($recommendation['date'] ?? null)) {
                return;
            }

            // Matched here, not in SQL: the model's date may not be a date at all.
            $forecasts
                ->filter(fn(WeatherForecast $forecast): bool => self::isOn($forecast, $recommendation['date']))
                ->each(fn(WeatherForecast $forecast) => $forecast->update([
                    'dressing_recommendations' => collect(Arr::wrap($recommendation['dressing'] ?? []))->join("\n"),
                    'activity_recommendations' => collect(Arr::wrap($recommendation['activities'] ?? []))->join("\n"),
                    'weather_recommendations' => $recommendation,
                ]));
        });

        $overview = $ai->structured(WeatherRecommendationsPrompt::overview($days));

        $mission->update([
            'dressing_recommendations' => collect(Arr::wrap($overview['dressing'] ?? []))->join("\n"),
            'activity_recommendations' => collect(Arr::wrap($overview['activities'] ?? []))->join("\n"),
            'weather_recommendations' => $overview,
        ]);
    }

    private static function isOn(WeatherForecast $forecast, string $date): bool
    {
        $day = $forecast->getAttribute('forecast_date');

        return $day instanceof CarbonInterface && $day->toDateString() === $date;
    }
}
