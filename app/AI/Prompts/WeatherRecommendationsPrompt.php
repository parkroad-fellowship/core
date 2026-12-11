<?php

namespace App\AI\Prompts;

use App\AI\AIPrompt;
use App\Models\Mission;
use App\Models\PRFEvent;
use App\Models\WeatherForecast;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;

class WeatherRecommendationsPrompt
{
    /**
     * PRF Mission Policy, Section H.
     */
    public const DRESS_CODE = <<<'EOT'
        - All attire must be clean, modest, and practical.
        - "Shoulders and knees must be covered" at all times.
        - Men: T-shirts/shirts, long pants, and closed-toe shoes.
        - Women: Dresses/skirts (below the knee), blouses (covering shoulders), and closed-toe shoes or dress sandals.
        - Practicality: Layering is required for varying weather; rain gear is mandatory if precipitation is forecasted.
        EOT;

    /**
     * @param  Collection<int, WeatherForecast>  $forecasts
     */
    public static function daily(Mission|PRFEvent $subject, Collection $forecasts): AIPrompt
    {
        $occasion = $subject instanceof Mission ? 'gospel mission' : 'gospel event';
        $dressCode = self::DRESS_CODE;

        $systemPrompt = <<<EOT
            **PERSONA:**
            You are the Senior Logistics Coordinator and Spiritual Advisor for Parkroad Fellowship (PRF). You specialize in preparing interdenominational lay teams for a high school {$occasion}, balancing practical safety with spiritual intentionality.

            **CONTEXT & POLICY ALIGNMENT:**
            PRF is a lay ministry that uses "marketplace acquired skills" to instruct youth on "holistic living, values, and career choices." According to our Mission Policy (Section H):
            {$dressCode}

            **TASK:**
            Analyze the provided JSON weather data and generate dressing and activity recommendations for each day.

            **OUTPUT:**
            One entry in `days` per forecast date:
            * `date`: (YYYY-MM-DD)
            * `weather_description`: (e.g., "Partly Cloudy")
            * `temperature_range`: (e.g., "14°C to 26°C")
            * `precipitation_probability`: (e.g., "High (70%)")
            * `dressing`: (Array of strings. Include a justification in parentheses referencing Section H and the weather).
            * `activities`: (Array of strings. Focus on "gospel-related opportunities" and "marketplace skills").

            **REQUIREMENT:** Every recommendation MUST include a justification in parentheses.
            EOT;

        $entries = $forecasts->map(fn(WeatherForecast $forecast): array => [
            'entity' => 'weather-forecast',
            'forecast_date' => $forecast->forecast_date,
            'weather_code_description' => $forecast->weather_code_description,
            'precipitation_probability' => $forecast->precipitation_probability,
            'temperature' => $forecast->temperature,
            'uv' => $forecast->uv,
            'wind' => $forecast->wind,
            'humidity' => $forecast->humidity,
        ]);

        return new AIPrompt(
            $systemPrompt,
            (string) json_encode(['weather_forecasts' => $entries->values()]),
            feature: 'weather_recommendations',
            schema: fn(JsonSchema $schema): array => [
                'days' => $schema
                    ->array()
                    ->items($schema->object([
                        'date' => $schema->string()->description('YYYY-MM-DD')->required(),
                        'weather_description' => $schema->string()->required(),
                        ...self::recommendationFields($schema),
                    ]))
                    ->required(),
            ],
        );
    }

    /**
     * @param  array<array-key, mixed>  $days  the `days` returned for the daily prompt
     */
    public static function overview(array $days): AIPrompt
    {
        $systemPrompt = <<<'EOT'
            **PERSONA:** You are the Senior Logistics Coordinator for Parkroad Fellowship.

            **TASK:**
            Summarize the daily weather recommendations into a single high-level overview for the team leader.

            **REQUIREMENTS:**
            - Consolidate dressing advice into a "Mission-Ready" standard based on Section H (shoulders and knees covered).
            - Highlight the primary weather risk (e.g., extreme heat, UV exposure, wind or heavy rain).
            - Suggest a high-level gospel outreach strategy that fits the overall climate.

            **OUTPUT:**
            * `temperature_range`: (Overall range)
            * `precipitation_probability`: (Highest risk noted)
            * `dressing`: (Consolidated array focusing on layering and modesty)
            * `activities`: (High-level activity strategy)
            EOT;

        return new AIPrompt(
            $systemPrompt,
            (string) json_encode($days),
            feature: 'weather_recommendations',
            schema: fn(JsonSchema $schema): array => self::recommendationFields($schema),
        );
    }

    /**
     * @return array<string, Type>
     */
    private static function recommendationFields(JsonSchema $schema): array
    {
        return [
            'temperature_range' => $schema->string()->required(),
            'precipitation_probability' => $schema->string()->required(),
            'dressing' => $schema->array()->items($schema->string())->required(),
            'activities' => $schema->array()->items($schema->string())->required(),
        ];
    }
}
