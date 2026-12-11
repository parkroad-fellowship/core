<?php

use App\AI\Agents\StructuredPromptAgent;
use App\Contracts\Services\AIServiceInterface;
use App\Jobs\Mission\GenerateWeatherRecommendationsJob;
use App\Models\Mission;
use App\Models\WeatherForecast;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();

    $this->mission = Mission::factory()->create();
    WeatherForecast::factory()->for($this->mission, 'weatherForecastable')->create(['forecast_date' => '2026-12-11']);

    configureIntegration([
        'ai.provider' => 'azure-foundry',
        'ai.endpoint' => 'https://prf-tenant.services.ai.azure.com',
        'ai.model' => 'gpt-5.4-mini',
        'ai.api_key' => 'tenant-ai-key',
    ]);
});

function fakeMissionRecommendations(string $date): void
{
    StructuredPromptAgent::fake([
        [
            'days' => [[
                'date' => $date,
                'weather_description' => 'Rain',
                'temperature_range' => '14-20',
                'precipitation_probability' => '80%',
                'dressing' => ['Rain jacket'],
                'activities' => ['Indoor rally'],
            ]],
        ],
        [
            'temperature_range' => '14-20',
            'precipitation_probability' => '80%',
            'dressing' => ['Layers'],
            'activities' => ['Plan indoor sessions'],
        ],
    ]);
}

it('stores daily and overview recommendations from structured output', function () {
    fakeMissionRecommendations('2026-12-11');
    $skipped = WeatherForecast::factory()->for($this->mission, 'weatherForecastable')->create([
        'forecast_date' => '2026-12-12',
    ]);

    new GenerateWeatherRecommendationsJob($this->mission)->handle(app(AIServiceInterface::class));

    expect(
        $this->mission->weatherForecasts()->whereDate('forecast_date', '2026-12-11')->first()->dressing_recommendations,
    )
        ->toBe('Rain jacket')
        ->and($this->mission->fresh()->dressing_recommendations)
        ->toBe('Layers')
        ->and($skipped->fresh()->dressing_recommendations)
        ->toBe($skipped->dressing_recommendations);
    StructuredPromptAgent::assertPrompted(fn($prompt) => str_contains(
        $prompt->agent->instructions(),
        'gospel mission',
    ));
});

it('ignores days the forecast does not have', function () {
    $before = $this->mission->weatherForecasts()->first()->dressing_recommendations;
    fakeMissionRecommendations('2030-01-01');

    new GenerateWeatherRecommendationsJob($this->mission)->handle(app(AIServiceInterface::class));

    expect($this->mission->weatherForecasts()->first()->dressing_recommendations)
        ->toBe($before)
        ->and($this->mission->fresh()->dressing_recommendations)
        ->toBe('Layers');
});

it('ignores a day whose date it cannot match', function (string $date) {
    $before = $this->mission->weatherForecasts()->first()->dressing_recommendations;
    fakeMissionRecommendations($date);

    new GenerateWeatherRecommendationsJob($this->mission)->handle(app(AIServiceInterface::class));

    expect($this->mission->weatherForecasts()->first()->dressing_recommendations)
        ->toBe($before)
        ->and($this->mission->fresh()->dressing_recommendations)
        ->toBe('Layers');
})->with(['Day 1', '11/12/2026']);
