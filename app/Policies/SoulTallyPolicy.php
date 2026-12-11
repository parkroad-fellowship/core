<?php

namespace App\Policies;

use App\Models\SoulTally;

class SoulTallyPolicy extends BasePolicy
{
    protected string $modelClass = SoulTally::class;
}
