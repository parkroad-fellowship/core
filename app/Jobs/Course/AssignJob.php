<?php

namespace App\Jobs\Course;

use App\Models\Course;
use App\Models\CourseGroup;
use App\Models\CourseMember;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

/**
 * Enrols a group's current members and/or chosen members on a course. Members already enrolled
 * are left as they are.
 */
class AssignJob
{
    use Dispatchable;

    /**
     * @param  array{group_ulid?: string|null, member_ulids?: list<string>}  $data
     */
    public function __construct(
        public array $data,
        public string $ulid,
    ) {}

    public function handle(): Course
    {
        $course = Course::query()->where('ulid', $this->ulid)->firstOrFail();

        DB::transaction(function () use ($course): void {
            $memberIds = Member::query()
                ->whereIn('ulid', $this->data['member_ulids'] ?? [])
                ->pluck('id');

            if (filled($this->data['group_ulid'] ?? null)) {
                $group = Group::query()->where('ulid', $this->data['group_ulid'])->firstOrFail();

                $this->linkGroup($course, $group);

                $memberIds = $memberIds->merge($this->currentMemberIds($group))->unique();
            }

            $enrolments = CourseMember::withTrashed()
                ->where('course_id', $course->id)
                ->whereIn('member_id', $memberIds)
                ->get()
                ->keyBy('member_id');

            foreach ($memberIds as $memberId) {
                $enrolment = $enrolments->get($memberId) ?? CourseMember::createOrFirst([
                    'course_id' => $course->id,
                    'member_id' => $memberId,
                ]);

                // A removed enrolment still holds the unique (course, member) pair.
                if ($enrolment->trashed()) {
                    $enrolment->restore();
                }
            }
        });

        return $course;
    }

    private function linkGroup(Course $course, Group $group): void
    {
        $link = CourseGroup::withTrashed()->createOrFirst(['course_id' => $course->id, 'group_id' => $group->id], [
            'start_date' => now()->toDateString(),
        ]);

        if ($link->trashed()) {
            $link->restore();
        }
    }

    /**
     * Members whose place in the group has started and not ended.
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function currentMemberIds(Group $group): \Illuminate\Support\Collection
    {
        return Member::query()
            ->whereIn(
                'id',
                GroupMember::query()
                    ->where('group_id', $group->id)
                    ->whereDate('start_date', '<=', now()->toDateString())
                    ->where(fn($query) => $query->whereNull('end_date')->orWhereDate(
                        'end_date',
                        '>=',
                        now()->toDateString(),
                    ))
                    ->select('member_id'),
            )
            ->pluck('id');
    }
}
