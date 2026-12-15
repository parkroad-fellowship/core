<?php

namespace App\Events\DebriefNote;

use App\Models\DebriefNote;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A debrief note was written or changed.
 */
class DebriefNoteSaved implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public DebriefNote $debriefNote,
    ) {}
}
