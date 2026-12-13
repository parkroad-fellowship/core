<?php

namespace App\Jobs\MissionSession;

use App\Jobs\Middleware\SkipWhenIntegrationMissing;
use App\Models\Mission;
use App\Services\Missions\SessionFiller;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fills a mission's sessions from its notes and recordings. One run waits per mission; the lock
 * is released as the run starts, so a note saved while it works queues the next one. That next
 * run waits for this one to finish, so it never reads, or is undone by, an older answer.
 */
#[Queue('long')]
// Releases while AI is paused or another run is working count as attempts.
#[Tries(30)]
#[MaxExceptions(1)]
#[Timeout(540)]
#[UniqueFor(900)]
class FillFromNotesJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public function __construct(
        public Mission $mission,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->mission->id;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            new SkipWhenIntegrationMissing(),
            new WithoutOverlapping((string) $this->mission->id)
                ->releaseAfter(60)
                ->expireAfter(600),
        ];
    }

    public function handle(SessionFiller $filler): void
    {
        $filler->fill($this->mission);
    }

    public function failed(Throwable $exception): void
    {
        // Nothing was written; the next note or transcript tries again.
        Log::error('Filling sessions failed', [
            'mission' => $this->mission->ulid,
            'error' => $exception->getMessage(),
        ]);
    }
}
