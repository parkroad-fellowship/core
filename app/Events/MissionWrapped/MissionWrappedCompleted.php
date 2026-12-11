<?php

namespace App\Events\MissionWrapped;

use App\Models\MissionWrapped;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A member's Wrapped is ready.
 */
class MissionWrappedCompleted implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public MissionWrapped $wrapped,
    ) {}
}
