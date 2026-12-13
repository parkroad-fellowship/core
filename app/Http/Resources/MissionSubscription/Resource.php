<?php

namespace App\Http\Resources\MissionSubscription;

use App\Models\Course;
use App\Services\Missions\CourseworkCheck;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class Resource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $coursework = app(CourseworkCheck::class);
        $missing = $coursework->missingFor($this->resource);

        return [
            'entity' => 'mission-subscription',

            'ulid' => $this->ulid,
            'status' => $this->status,
            'mission_role' => $this->mission_role,

            'missing_courses' => $missing->map(fn(Course $course) => [
                'ulid' => $course->ulid,
                'name' => $course->name,
            ])->values(),
            'is_exempt' => $this->exempted_at !== null,
            'exemption' => $this->exempted_at === null
                ? null
                : [
                    'by' => $this->exemptedBy?->name,
                    'at' => $this->exempted_at,
                    'reason' => $this->exemption_reason,
                ],
            'is_held' => $coursework->isHeld($this->resource, $missing),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,

            'mission' => new \App\Http\Resources\Mission\Resource($this->whenLoaded('mission')),
            'member' => new \App\Http\Resources\Member\Resource($this->whenLoaded('member')),
        ];
    }
}
