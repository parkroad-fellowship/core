<?php

namespace App\Events\MissionSubscription;

use App\Models\MissionSubscription;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * The mission desk exempted a member from a mission's coursework.
 */
class MissionSubscriptionExempted implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public MissionSubscription $missionSubscription,
    ) {}
}
