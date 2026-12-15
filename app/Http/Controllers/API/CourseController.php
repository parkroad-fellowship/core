<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Course\AssignRequest;
use App\Http\Resources\Course\Resource;
use App\Jobs\Course\AssignJob;
use App\Models\Course;
use App\Models\CourseMember;

class CourseController extends Controller
{
    protected ?string $modelClass = Course::class;

    protected ?string $resourceClass = Resource::class;

    public function progress(string $ulid): \App\Http\Resources\CourseProgress\Resource
    {
        $this->authorize('viewAny', CourseMember::class);

        return $this->progressResource(Course::query()->where('ulid', $ulid)->firstOrFail());
    }

    public function assign(AssignRequest $request, string $ulid): \App\Http\Resources\CourseProgress\Resource
    {
        return $this->progressResource(AssignJob::dispatchSync($request->validated(), $ulid));
    }

    private function progressResource(Course $course): \App\Http\Resources\CourseProgress\Resource
    {
        return new \App\Http\Resources\CourseProgress\Resource($course->load([
            'courseMembers' => fn($query) => $query->whereHas('member')->with('member:id,ulid,full_name'),
        ]));
    }
}
