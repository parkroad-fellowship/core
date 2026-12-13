<?php

namespace App\Events\MissionSubscription;

use App\Models\MissionSubscription;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A held application has no coursework left to complete.
 */
class HeldApplicationCleared implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public MissionSubscription $missionSubscription,
    ) {}
}
