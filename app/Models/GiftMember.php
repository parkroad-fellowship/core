<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A member's gift. A model, so attaching fills `tenant_id`.
 */
class GiftMember extends Pivot
{
    use BelongsToTenant;

    protected $table = 'gift_member';

    public $incrementing = true;
}
