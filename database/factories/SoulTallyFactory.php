<?php

namespace Database\Factories;

use App\Enums\PRFSoulDecisionType;
use App\Models\Mission;
use App\Models\SoulTally;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SoulTally>
 */
class SoulTallyFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'mission_id' => Mission::factory(),
            'decision_type' => PRFSoulDecisionType::SALVATION,
            'count' => fake()->numberBetween(1, 200),
        ];
    }
}
