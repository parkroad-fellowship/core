<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A member's department. A model, so attaching fills `tenant_id`.
 */
class DepartmentMember extends Pivot
{
    use BelongsToTenant;

    protected $table = 'department_member';

    public $incrementing = true;
}
