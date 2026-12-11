<?php

namespace App\Services\Wrapped\Sections;

use App\Enums\PRFCompletionStatus;
use App\Models\CourseMember;
use App\Models\EventSubscription;
use App\Models\LessonMember;
use App\Models\Member;
use App\Models\PrayerResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Learning, prayer and events. Shown in the apps only, never to supporters.
 */
class BeyondSection
{
    /**
     * A null year means all time.
     *
     * @return array{
     *     learning: array{
     *         courses_completed: int,
     *         total_courses_enrolled: int,
     *         lessons_completed: int,
     *         learning_progress_percentage: float|int,
     *         learning_streak: int,
     *         favorite_course: array{ulid: string, name: string, progress_percentage: float}|null,
     *     },
     *     prayer: array{prayer_responses: int, prayer_consistency_days: int},
     *     events: array{events_attended: int, upcoming_events: int},
     * }
     */
    public function compute(Member $member, ?int $year): array
    {
        return [
            'learning' => $this->learning($member, $year),
            'prayer' => $this->prayer($member, $year),
            'events' => $this->events($member, $year),
        ];
    }

    /**
     * @return array{
     *     courses_completed: int,
     *     total_courses_enrolled: int,
     *     lessons_completed: int,
     *     learning_progress_percentage: float|int,
     *     learning_streak: int,
     *     favorite_course: array{ulid: string, name: string, progress_percentage: float}|null,
     * }
     */
    private function learning(Member $member, ?int $year): array
    {
        $courses = CourseMember::query()
            ->with('course')
            ->where('member_id', $member->id)
            ->when($year, fn(Builder $query) => $query->whereYear('created_at', $year))
            ->get();

        $lessonsCompleted = LessonMember::query()
            ->where('member_id', $member->id)
            ->where('completion_status', PRFCompletionStatus::COMPLETE)
            ->when($year, fn(Builder $query) => $query->whereYear('completed_at', $year))
            ->count();

        $favourite = $courses->sortByDesc('percent_complete')->first();

        return [
            'courses_completed' => $courses->where('completion_status', PRFCompletionStatus::COMPLETE)->count(),
            'total_courses_enrolled' => $courses->count(),
            'lessons_completed' => $lessonsCompleted,
            'learning_progress_percentage' => $courses->isNotEmpty()
                ? round((float) ($courses->avg('percent_complete') ?? 0), 2)
                : 0,
            'learning_streak' => $this->learningStreak($member, $year),
            'favorite_course' => $favourite?->course
                ? [
                    'ulid' => $favourite->course->ulid,
                    'name' => $favourite->course->name,
                    'progress_percentage' => $favourite->percent_complete,
                ] : null,
        ];
    }

    /**
     * The longest run of lesson completions in which each is at most two days after the one before it
     * (the longest run in the period, not only the run ending at the latest completion).
     */
    private function learningStreak(Member $member, ?int $year): int
    {
        $completions = LessonMember::query()
            ->where('member_id', $member->id)
            ->where('completion_status', PRFCompletionStatus::COMPLETE)
            ->when($year, fn(Builder $query) => $query->whereYear('completed_at', $year))
            ->orderBy('completed_at', 'desc')
            ->toBase()
            ->pluck('completed_at')
            ->values();

        if ($completions->isEmpty()) {
            return 0;
        }

        $streak = 1;
        $maxStreak = 1;
        $previous = null;

        foreach ($completions as $index => $completedAt) {
            /** @var ?string $completedAt */
            $current = Carbon::parse($completedAt);

            if ($index > 0 && $previous !== null) {
                if ($previous->diffInDays($current, absolute: true) <= 2) {
                    $streak++;
                    $maxStreak = max($maxStreak, $streak);
                } else {
                    $streak = 1;
                }
            }

            $previous = $current;
        }

        return $maxStreak;
    }

    /**
     * @return array{prayer_responses: int, prayer_consistency_days: int}
     */
    private function prayer(Member $member, ?int $year): array
    {
        $responses = PrayerResponse::query()
            ->where('member_id', $member->id)
            ->when($year, fn(Builder $query) => $query->whereYear('created_at', $year))
            ->get(['created_at']);

        return [
            'prayer_responses' => $responses->count(),
            'prayer_consistency_days' => $responses
                ->map(fn(PrayerResponse $response): ?string => $response->created_at?->format('Y-m-d'))
                ->unique()
                ->count(),
        ];
    }

    /**
     * @return array{events_attended: int, upcoming_events: int}
     */
    private function events(Member $member, ?int $year): array
    {
        $subscriptions = EventSubscription::query()
            ->where('member_id', $member->id)
            ->when($year, fn(Builder $query) => $query->whereYear('created_at', $year));

        return [
            'events_attended' => (clone $subscriptions)->count(),
            'upcoming_events' => (clone $subscriptions)
                ->whereHas('prfEvent', function (Builder $events): void {
                    $events->where('start_date', '>', now()->toDateString());
                })
                ->count(),
        ];
    }
}
