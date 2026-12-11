<?php

use App\AI\Agents\StructuredPromptAgent;
use App\Contracts\Services\AIServiceInterface;
use App\Jobs\PRFEvent\GenerateWeatherRecommendationsJob;
use App\Models\PRFEvent;
use App\Models\WeatherForecast;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();

    $this->event = PRFEvent::factory()->create();
    WeatherForecast::factory()->for($this->event, 'weatherForecastable')->create(['forecast_date' => '2026-12-11']);

    configureIntegration([
        'ai.provider' => 'azure-foundry',
        'ai.endpoint' => 'https://prf-tenant.services.ai.azure.com',
        'ai.model' => 'gpt-5.4-mini',
        'ai.api_key' => 'tenant-ai-key',
    ]);
});

function fakePRFEventRecommendations(string $date): void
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
    fakePRFEventRecommendations('2026-12-11');

    new GenerateWeatherRecommendationsJob($this->event)->handle(app(AIServiceInterface::class));

    expect($this->event->weatherForecasts()->first()->dressing_recommendations)
        ->toBe('Rain jacket')
        ->and($this->event->fresh()->dressing_recommendations)
        ->toBe('Layers');
    StructuredPromptAgent::assertPrompted(fn($prompt) => str_contains($prompt->agent->instructions(), 'gospel event'));
});

it('ignores days the forecast does not have', function () {
    $before = $this->event->weatherForecasts()->first()->dressing_recommendations;
    fakePRFEventRecommendations('2030-01-01');

    new GenerateWeatherRecommendationsJob($this->event)->handle(app(AIServiceInterface::class));

    expect($this->event->weatherForecasts()->first()->dressing_recommendations)
        ->toBe($before)
        ->and($this->event->fresh()->dressing_recommendations)
        ->toBe('Layers');
});

it('ignores a day whose date it cannot match', function (string $date) {
    $before = $this->event->weatherForecasts()->first()->dressing_recommendations;
    fakePRFEventRecommendations($date);

    new GenerateWeatherRecommendationsJob($this->event)->handle(app(AIServiceInterface::class));

    expect($this->event->weatherForecasts()->first()->dressing_recommendations)
        ->toBe($before)
        ->and($this->event->fresh()->dressing_recommendations)
        ->toBe('Layers');
})->with(['Day 1', '11/12/2026']);
