<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A course recommended for a mission. A model, so attaching fills `tenant_id`.
 */
class CourseMission extends Pivot
{
    use BelongsToTenant;

    protected $table = 'course_mission';

    public $incrementing = true;
}
