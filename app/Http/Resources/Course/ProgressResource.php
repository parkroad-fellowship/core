<?php

namespace App\Http\Resources\Course;

use App\Enums\PRFCompletionStatus;
use App\Models\CourseMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * How everyone enrolled on a course is getting on. Deleted members are not counted.
 *
 * @mixin \App\Models\Course
 */
class ProgressResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Collection<int, CourseMember> $enrolments */
        $enrolments = $this
            ->courseMembers()
            ->whereHas('member')
            ->with('member:id,ulid,full_name')
            ->get()
            ->sortBy('member.full_name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return [
            'entity' => 'course-progress',

            'ulid' => $this->ulid,

            'enrolled' => $enrolments->count(),
            'finished' => $enrolments->where('completion_status', PRFCompletionStatus::COMPLETE)->count(),
            'average_percent' => round((float) $enrolments->avg('percent_complete'), 2),

            'members' => $enrolments->map(fn(CourseMember $enrolment): array => [
                'ulid' => $enrolment->member->ulid,
                'full_name' => $enrolment->member->full_name,
                'status' => $enrolment->completion_status,
                'percent' => $enrolment->percent_complete,
            ])->all(),
        ];
    }
}
