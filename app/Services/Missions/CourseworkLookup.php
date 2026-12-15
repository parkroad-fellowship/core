<?php

namespace App\Services\Missions;

use App\Enums\PRFCompletionStatus;
use App\Models\Course;
use App\Models\CourseMember;
use App\Models\MissionSubscription;
use Illuminate\Database\Eloquent\Collection;

/**
 * Missing coursework for many subscriptions at once: one query for the missions' courses and one
 * for the members' completed ones, however many rows. It remembers what it read, so keep an
 * instance no longer than the request it serves.
 */
class CourseworkLookup
{
    /**
     * @var array<int, list<Course>> mission id => its courses
     */
    private array $courses = [];

    /**
     * @var array<int, array<int, true>> member id => completed course ids, as keys
     */
    private array $completed = [];

    /**
     * @param  iterable<MissionSubscription>  $subscriptions
     */
    public function prime(iterable $subscriptions): void
    {
        $rows = collect($subscriptions);

        $this->loadCourses(
            $rows
                ->pluck('mission_id')
                ->unique()
                ->reject(fn(int $id) => isset($this->courses[$id])),
        );
        $this->loadCompleted(
            $rows
                ->pluck('member_id')
                ->unique()
                ->reject(fn(int $id) => isset($this->completed[$id])),
        );
    }

    /**
     * @return Collection<int, Course>
     */
    public function missing(MissionSubscription $subscription): Collection
    {
        $this->prime([$subscription]);

        return new Collection(array_values(array_filter(
            $this->courses[$subscription->mission_id],
            fn(Course $course) => !isset($this->completed[$subscription->member_id][$course->id]),
        )));
    }

    /**
     * @param  \Illuminate\Support\Collection<array-key, int>  $missionIds
     */
    private function loadCourses(\Illuminate\Support\Collection $missionIds): void
    {
        if ($missionIds->isEmpty()) {
            return;
        }

        foreach ($missionIds as $missionId) {
            $this->courses[$missionId] = [];
        }

        Course::query()
            ->join('course_mission', 'course_mission.course_id', '=', 'courses.id')
            ->whereIn('course_mission.mission_id', $missionIds->all())
            ->orderBy('courses.name')
            ->get(['courses.*', 'course_mission.mission_id as for_mission_id'])
            ->each(function (Course $course): void {
                $this->courses[(int) $course->getAttribute('for_mission_id')][] = $course;
            });
    }

    /**
     * @param  \Illuminate\Support\Collection<array-key, int>  $memberIds
     */
    private function loadCompleted(\Illuminate\Support\Collection $memberIds): void
    {
        if ($memberIds->isEmpty()) {
            return;
        }

        foreach ($memberIds as $memberId) {
            $this->completed[$memberId] = [];
        }

        CourseMember::query()
            ->whereIn('member_id', $memberIds->all())
            ->where('completion_status', PRFCompletionStatus::COMPLETE)
            ->get(['member_id', 'course_id'])
            ->each(function (CourseMember $row): void {
                $this->completed[$row->member_id][$row->course_id] = true;
            });
    }
}
