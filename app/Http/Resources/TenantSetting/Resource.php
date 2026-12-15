<?php

namespace App\Http\Resources\TenantSetting;

use App\Settings\TenantSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class Resource extends JsonResource
{
    /**
     * @param  Collection<int, \App\Models\Course>  $defaultMissionCourses
     */
    public function __construct(
        private readonly TenantSettings $settings,
        private readonly Collection $defaultMissionCourses,
    ) {
        parent::__construct($settings);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'entity' => 'tenant-setting',

            'organization_name' => $this->settings->organizationName,
            'features' => $this->settings->features,
            'paybill_number' => $this->settings->paybillNumber,
            'mpesa_line_number' => $this->settings->mpesaLineNumber,
            'default_mission_courses' => \App\Http\Resources\Course\Resource::collection($this->defaultMissionCourses),
        ];
    }
}
