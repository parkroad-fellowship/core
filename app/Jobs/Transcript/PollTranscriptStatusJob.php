<?php

namespace App\Jobs\Transcript;

use App\Contracts\Services\SpeechToTextServiceInterface;
use App\Enums\PRFTranscriptionStatus;
use App\Jobs\Middleware\SkipWhenIntegrationMissing;
use App\Jobs\Transcript\Concerns\StoresTranscriptText;
use App\Models\Transcript;
use App\Services\SpeechToText\SpeechTranscriptParser;
use Closure;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Checks one transcription and, once Azure finishes, stores the result. While Azure is still
 * working it queues the next check. The unique lock is released as the job starts, otherwise
 * that next check would be dropped.
 */
#[Queue('long')]
#[Tries(30)]
#[MaxExceptions(3)]
#[Backoff([30, 120, 300])]
#[Timeout(540)]
#[UniqueFor(900)]
class PollTranscriptStatusJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Queueable;
    use StoresTranscriptText;

    private const MAX_WAIT_HOURS = 6;

    public function __construct(
        public Transcript $transcript,
    ) {}

    public function uniqueId(): string
    {
        return $this->transcript->ulid;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new SkipWhenIntegrationMissing()];
    }

    public function handle(SpeechToTextServiceInterface $stt, SpeechTranscriptParser $parser): void
    {
        $statusURL = (string) $this->transcript->transcription_status_url;
        $response = $stt->getTranscriptionStatus($statusURL);
        $status = PRFTranscriptionStatus::fromValue($response['status']);

        match ($status) {
            PRFTranscriptionStatus::NOT_STARTED, PRFTranscriptionStatus::RUNNING => $this->wait(
                $statusURL,
                $status,
                $response,
            ),
            PRFTranscriptionStatus::FAILED => $this->recordFailure($statusURL, $response),
            PRFTranscriptionStatus::SUCCEEDED => $this->store($stt, $parser, $statusURL, $response),
        };
    }

    public function failed(Throwable $exception): void
    {
        $this->transcript->update([
            'status' => PRFTranscriptionStatus::FAILED,
            'error' => $exception->getMessage(),
        ]);

        Log::error('Transcription polling failed', [
            'transcript' => $this->transcript->ulid,
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function wait(string $statusURL, PRFTranscriptionStatus $status, array $response): void
    {
        $submittedAt = $this->transcript->submitted_at ?? $this->transcript->created_at;

        if ($submittedAt?->lt(now()->subHours(self::MAX_WAIT_HOURS))) {
            $this->whileCurrent($statusURL, fn(Transcript $transcript) => $transcript->update([
                'status' => PRFTranscriptionStatus::FAILED,
                'error' => 'Azure did not finish within ' . self::MAX_WAIT_HOURS . ' hours.',
                'transcription_request_meta' => $response,
            ]));

            return;
        }

        if ($this->whileCurrent($statusURL, fn(Transcript $transcript) => $transcript->update([
            'status' => $status,
            'transcription_request_meta' => $response,
        ]))) {
            self::dispatch($this->transcript)->delay(now()->addMinutes(2));
        }
    }

    /**
     * @param  array{status: string, properties?: array<string, mixed>}  $response
     */
    private function recordFailure(string $statusURL, array $response): void
    {
        $error = data_get($response, 'properties.error.message');

        $this->whileCurrent($statusURL, fn(Transcript $transcript) => $transcript->update([
            'status' => PRFTranscriptionStatus::FAILED,
            'error' => is_string($error) ? $error : 'Azure could not transcribe the recording.',
            'transcription_request_meta' => $response,
        ]));
    }

    /**
     * @param  array{status: string, links?: array{files?: string}}  $response
     */
    private function store(
        SpeechToTextServiceInterface $stt,
        SpeechTranscriptParser $parser,
        string $statusURL,
        array $response,
    ): void {
        $files = $stt->getTranscriptionFiles($response['links']['files'] ?? '');
        $file = collect($files['values'])->firstWhere('kind', 'Transcription');

        if ($file === null) {
            throw new RuntimeException('Azure returned no transcription file.');
        }

        $result = Http::get($file['links']['contentUrl'])->throw()->json();
        $speech = $parser->parse(is_array($result) ? $result : []);

        // The status changes together with the content, so listeners see the whole transcript.
        $stored = $this->whileCurrent($statusURL, fn(Transcript $transcript) => $transcript->update([
            'text_media_id' => $this->storeTextFile($transcript, $speech->text),
            'transcription_content' => $speech->text,
            'transcription_content_url' => null,
            'phrases' => $speech->phrases,
            'locale' => $speech->locale,
            'duration_seconds' => $speech->durationSeconds ?? $transcript->duration_seconds,
            'speaker_count' => $speech->speakerCount,
            'transcription_meta' => $files,
            'transcription_request_meta' => $response,
            'error' => null,
            'status' => PRFTranscriptionStatus::SUCCEEDED,
        ]));

        if (!$stored) {
            return;
        }

        try {
            $stt->deleteTranscription($statusURL);
        } catch (Throwable $exception) {
            // Azure removes it itself after its time to live.
            Log::warning('Could not delete the Azure transcription', [
                'transcript' => $this->transcript->ulid,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Writes only while the Azure request that was polled is still the transcript's own: it may
     * have been sent again meanwhile, and the old answer must not stand for the new one.
     *
     * @param  Closure(Transcript): mixed  $write
     */
    private function whileCurrent(string $statusURL, Closure $write): bool
    {
        return DB::transaction(function () use ($statusURL, $write): bool {
            $transcript = Transcript::query()->whereKey($this->transcript->id)->lockForUpdate()->first();

            if ($transcript === null || (string) $transcript->transcription_status_url !== $statusURL) {
                return false;
            }

            $write($transcript);

            return true;
        });
    }
}
