<?php

namespace App\Listeners\CourseMember;

use App\Enums\PRFMissionSubscriptionStatus;
use App\Events\CourseMember\CourseCompleted;
use App\Events\MissionSubscription\HeldApplicationCleared;
use App\Models\CourseMission;
use App\Models\MissionSubscription;
use App\Services\Missions\CourseworkCheck;

/**
 * Finds the applications the completed course was holding and that nothing else holds now.
 */
class ClearHeldApplications
{
    public function __construct(
        private CourseworkCheck $coursework,
    ) {}

    public function handle(CourseCompleted $event): void
    {
        if (!$this->coursework->holdIsOn()) {
            return;
        }

        MissionSubscription::query()
            ->upcoming()
            ->where('member_id', $event->courseMember->member_id)
            ->where('status', '!=', PRFMissionSubscriptionStatus::APPROVED)
            ->whereNull('exempted_at')
            ->whereIn(
                'mission_id',
                CourseMission::query()->where('course_id', $event->courseMember->course_id)->select('mission_id'),
            )
            ->get()
            ->filter(fn(MissionSubscription $subscription) => $this->coursework->missingFor($subscription)->isEmpty())
            ->each(fn(MissionSubscription $subscription) => HeldApplicationCleared::dispatch($subscription));
    }
}
