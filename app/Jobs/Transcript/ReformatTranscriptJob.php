<?php

namespace App\Jobs\Transcript;

use App\Jobs\Transcript\Concerns\StoresTranscriptText;
use App\Models\Transcript;
use App\Services\SpeechToText\SpeechTranscriptParser;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lays a transcript's stored phrases out again. Nothing is sent to Azure, and the words do not
 * change, so its summary still stands.
 */
#[Queue('long')]
#[Tries(3)]
#[Backoff([30, 120, 300])]
#[Timeout(120)]
class ReformatTranscriptJob implements ShouldQueue
{
    use Queueable;
    use StoresTranscriptText;

    public function __construct(
        public Transcript $transcript,
    ) {}

    public function handle(SpeechTranscriptParser $parser): void
    {
        $phrases = $this->transcript->phrases;

        if ($phrases === null || $phrases === []) {
            return;
        }

        $text = $parser->format($phrases);

        $this->transcript->update([
            'text_media_id' => $this->storeTextFile($this->transcript, $text),
            'transcription_content' => $text,
        ]);
    }

    public function failed(Throwable $exception): void
    {
        // The transcript is still the one it was, so its status is left alone.
        Log::error('Transcript could not be reformatted', [
            'transcript' => $this->transcript->ulid,
            'error' => $exception->getMessage(),
        ]);
    }
}
