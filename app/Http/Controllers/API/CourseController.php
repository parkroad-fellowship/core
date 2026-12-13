<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Course\AssignRequest;
use App\Http\Resources\Course\ProgressResource;
use App\Http\Resources\Course\Resource;
use App\Jobs\Course\AssignJob;
use App\Models\Course;
use App\Models\CourseMember;

class CourseController extends Controller
{
    protected ?string $modelClass = Course::class;

    protected ?string $resourceClass = Resource::class;

    public function progress(string $ulid): ProgressResource
    {
        $this->authorize('viewAny', CourseMember::class);

        return new ProgressResource(Course::query()->where('ulid', $ulid)->firstOrFail());
    }

    public function assign(AssignRequest $request, string $ulid): ProgressResource
    {
        return new ProgressResource(AssignJob::dispatchSync($request->validated(), $ulid));
    }
}
