<?php

namespace App\Events\Transcript;

use App\Models\Transcript;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A recording's transcript is ready.
 */
class TranscriptSucceeded implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public Transcript $transcript,
    ) {}
}
