<?php

namespace App\Events\CourseMember;

use App\Models\CourseMember;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A member completed a course.
 */
class CourseCompleted implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public CourseMember $courseMember,
    ) {}
}
