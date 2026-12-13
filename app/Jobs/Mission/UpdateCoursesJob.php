<?php

namespace App\Jobs\Mission;

use App\Models\Course;
use App\Models\Mission;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Replaces the coursework recommended for a mission.
 */
class UpdateCoursesJob
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
        public string $ulid,
    ) {}

    public function handle(): void
    {
        $mission = Mission::query()->where('ulid', $this->ulid)->firstOrFail();

        $mission
            ->courses()
            ->sync(
                Course::query()
                    ->whereIn('ulid', (array) $this->data['course_ulids'])
                    ->pluck('id'),
            );
    }
}
