<?php

namespace App\Jobs\Transcript;

use App\Contracts\Services\SpeechToTextServiceInterface;
use App\Enums\PRFTranscriptionStatus;
use App\Jobs\Middleware\SkipWhenIntegrationMissing;
use App\Models\Transcript;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Sends a transcript's audio to Azure. Running it again starts the transcript over, in place.
 */
#[Queue('long')]
#[Tries(30)]
#[MaxExceptions(3)]
#[Backoff([30, 120, 300])]
#[Timeout(540)]
class SubmitTranscriptionJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Transcript $transcript,
    ) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new SkipWhenIntegrationMissing()];
    }

    public function handle(SpeechToTextServiceInterface $stt): void
    {
        $transcript = $this->transcript;
        $media = $transcript->media;

        if ($media === null) {
            throw new RuntimeException('The recording no longer exists.');
        }

        // Longer than the polling cap: Azure may only fetch the audio when the job leaves its queue.
        $audioURL = $media->disk === 'azure' ? $media->getTemporaryUrl(now()->addHours(12)) : $media->getUrl();
        $name = $transcript->transcriptable_type?->getName() ?? 'Recording';

        $response = $stt->transcribe([$audioURL], "{$name} Audio: {$transcript->ulid}");

        $transcript->textFile?->delete();

        $transcript->update([
            'status' => PRFTranscriptionStatus::NOT_STARTED,
            'error' => null,
            'transcription_content' => null,
            'text_media_id' => null,
            'phrases' => null,
            'locale' => null,
            'duration_seconds' => null,
            'speaker_count' => null,
            'transcription_status_url' => $response['self'],
            'submitted_at' => now(),
            'transcription_request_meta' => $response,
        ]);

        PollTranscriptStatusJob::dispatch($transcript)->delay(now()->addMinutes(2));
    }

    public function failed(Throwable $exception): void
    {
        $this->transcript->update([
            'status' => PRFTranscriptionStatus::FAILED,
            'error' => $exception->getMessage(),
        ]);

        Log::error('Transcription could not be submitted', [
            'transcript' => $this->transcript->ulid,
            'error' => $exception->getMessage(),
        ]);
    }
}
