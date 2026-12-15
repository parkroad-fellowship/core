<?php

namespace App\Events\MissionSession;

use App\Models\MissionSession;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A person added a session to a mission. Sessions the AI writes raise SessionsFilledByAI instead.
 */
class MissionSessionAdded implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public MissionSession $missionSession,
        public ?int $addedByUserId = null,
    ) {}
}
