<?php

namespace App\Jobs\Mission;

use App\Models\Course;
use App\Models\Mission;
use App\Settings\TenantSettings;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * A new mission starts with the tenant's default coursework.
 */
class AttachDefaultCoursesJob
{
    use Dispatchable;

    public function __construct(
        public Mission $mission,
    ) {}

    public function handle(): void
    {
        $ulids = TenantSettings::fromCurrentTenant()->existingDefaultMissionCourseULIDs();

        if ($ulids === []) {
            return;
        }

        $this->mission->courses()->syncWithoutDetaching(Course::query()->whereIn('ulid', $ulids)->pluck('id'));
    }
}
