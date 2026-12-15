<?php

namespace App\Jobs\TenantSetting;

use App\Enums\PRFFeature;
use App\Models\AppSetting;
use Illuminate\Foundation\Bus\Dispatchable;

class UpdateCourseworkJob
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
    ) {}

    public function handle(): void
    {
        AppSetting::set(
            'feature.' . PRFFeature::HOLD_APPLICATIONS_FOR_COURSEWORK->value,
            filter_var($this->data['hold_applications'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            'features',
            'boolean',
        );

        AppSetting::set(
            'missions.default_course_ulids',
            array_values((array) $this->data['default_mission_course_ulids']),
            'missions',
            'array',
        );
    }
}
