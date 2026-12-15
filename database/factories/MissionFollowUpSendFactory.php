<?php

namespace Database\Factories;

use App\Models\Mission;
use App\Models\MissionFollowUpSend;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MissionFollowUpSend>
 */
class MissionFollowUpSendFactory extends Factory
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
            'kind' => MissionFollowUpSend::DAY_AFTER,
            'sent_on' => $this->faker->date(),
            'sent_at' => now(),
        ];
    }
}
