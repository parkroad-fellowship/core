<?php

namespace App\Events\MissionSession;

use App\Models\Mission;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A run of the AI session filler changed a mission's sessions or recordings.
 */
class SessionsFilledByAI implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public Mission $mission,
        public int $changed,
    ) {}
}
