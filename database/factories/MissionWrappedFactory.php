<?php

namespace Database\Factories;

use App\Enums\PRFProcessingStatus;
use App\Models\Member;
use App\Models\MissionWrapped;
use App\Services\Wrapped\WrappedData;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MissionWrapped>
 */
class MissionWrappedFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory(),
            'year' => now()->year,
            'status' => PRFProcessingStatus::PENDING,
            'with_narrative' => true,
        ];
    }

    public function completed(?WrappedData $data = null): static
    {
        return $this->state(function (array $attributes) use ($data): array {
            $data ??= self::sampleData((int) $attributes['year']);

            return [
                'year' => $data->year ?? $attributes['year'],
                'status' => PRFProcessingStatus::COMPLETED,
                'data' => $data->toArray(),
                'file_path' => 'mission-wrappeds/' . fake()->uuid() . '.pdf',
                'completed_at' => now(),
            ];
        });
    }

    public function failed(): static
    {
        return $this->state(fn(): array => [
            'status' => PRFProcessingStatus::FAILED,
            'error' => 'Generation failed.',
        ]);
    }

    private static function sampleData(int $year): WrappedData
    {
        return new WrappedData(
            memberName: 'Jane Doe',
            year: $year,
            computedAt: CarbonImmutable::now(),
            field: [
                'missions_count' => 1,
                'days_on_field' => 2,
                'sessions_facilitated' => 1,
                'hours_facilitating' => 1.5,
                'roles' => [],
                'first_mission' => null,
                'busiest_month' => ['month' => 3, 'count' => 1],
                'longest_streak' => 1,
                'favourite_mission_type' => null,
            ],
            reach: [
                'schools_count' => 1,
                'schools' => [],
                'students_reached' => 200,
                'new_schools_count' => 1,
                'kilometres_travelled' => null,
            ],
            impact: [
                'decisions_total' => 12,
                'decisions_by_type' => [],
                'standout_mission' => null,
            ],
            team: ['teammates_count' => 0, 'top_teammates' => []],
            beyond: [
                'learning' => [
                    'courses_completed' => 0,
                    'total_courses_enrolled' => 0,
                    'lessons_completed' => 0,
                    'learning_progress_percentage' => 0,
                    'learning_streak' => 0,
                    'favorite_course' => null,
                ],
                'prayer' => ['prayer_responses' => 0, 'prayer_consistency_days' => 0],
                'events' => ['events_attended' => 0, 'upcoming_events' => 0],
            ],
            growth: [
                'previous_year' => null,
                'changes' => null,
                'badges' => [],
                'lifetime' => [
                    'missions_count' => 1,
                    'schools_count' => 1,
                    'decisions_total' => 12,
                    'first_year' => $year,
                ],
                'upcoming_missions_count' => null,
            ],
        );
    }
}
