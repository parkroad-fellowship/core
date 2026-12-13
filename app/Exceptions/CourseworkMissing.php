<?php

namespace App\Exceptions;

use App\Models\Course;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The application is held: the member has not completed the mission's coursework and has not
 * been exempted.
 */
class CourseworkMissing extends RuntimeException implements ShouldntReport
{
    /**
     * @param  Collection<int, Course>  $courses
     */
    public function __construct(
        public Collection $courses,
    ) {
        parent::__construct('Coursework still needed: ' . $courses->pluck('name')->implode(', ') . '.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'code' => 'coursework_missing',
            'message' => $this->getMessage(),
            'courses' => $this->courses->map(fn(Course $course) => [
                'ulid' => $course->ulid,
                'name' => $course->name,
            ])->values(),
        ], 422);
    }
}
