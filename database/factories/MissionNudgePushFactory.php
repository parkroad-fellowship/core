<?php

namespace Database\Factories;

use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionNudgePush;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MissionNudgePush>
 */
class MissionNudgePushFactory extends Factory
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
            'member_id' => Member::factory(),
            'sent_on' => $this->faker->date(),
            'sent_at' => now(),
        ];
    }
}
