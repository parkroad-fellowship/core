<?php

namespace App\Jobs\Transcript;

use App\Contracts\Services\AudioConverterInterface;
use App\Enums\PRFMorphType;
use App\Enums\PRFTranscriptionStatus;
use App\Jobs\Middleware\SkipWhenIntegrationMissing;
use App\Models\Mission;
use App\Models\MissionQuestion;
use App\Models\MissionSession;
use App\Models\PRFEvent;
use App\Models\Transcript;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Converts an uploaded recording to the audio speech recognition expects, then queues it.
 */
#[Queue('long')]
#[Tries(30)]
#[MaxExceptions(3)]
#[Backoff([30, 120, 300])]
#[Timeout(540)]
class ProcessAudioTranscriptJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Media $media,
        public MissionSession|MissionQuestion|PRFEvent|Mission $transcriptable,
        public ?string $recordedAt = null,
        public ?int $durationSeconds = null,
    ) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new SkipWhenIntegrationMissing()];
    }

    public function handle(AudioConverterInterface $converter): void
    {
        if (!Str::of((string) $this->media->mime_type)->contains('audio')) {
            return;
        }

        $transcriptable = $this->transcriptable;
        $audio = $this->convert($converter);

        $transcript = Transcript::create([
            'mission_session_id' => $transcriptable instanceof MissionSession ? $transcriptable->id : null,
            'transcriptable_id' => $transcriptable->id,
            'transcriptable_type' => match (true) {
                $transcriptable instanceof MissionSession => PRFMorphType::MISSION_SESSION,
                $transcriptable instanceof MissionQuestion => PRFMorphType::MISSION_QUESTION,
                $transcriptable instanceof Mission => PRFMorphType::MISSION,
                default => PRFMorphType::EVENT,
            },
            'media_id' => $audio->id,
            'status' => PRFTranscriptionStatus::NOT_STARTED,
            'recorded_at' => $this->recordedAt === null
                ? null
                : Carbon::parse($this->recordedAt)->setTimezone(config()->string('app.timezone')),
            'duration_seconds' => $this->durationSeconds,
        ]);

        SubmitTranscriptionJob::dispatch($transcript);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Audio conversion failed', [
            'media' => $this->media->id,
            'transcriptable' => $this->transcriptable->ulid,
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * Two uploads often share a file name, so each run works in its own directory.
     */
    private function convert(AudioConverterInterface $converter): Media
    {
        $directory = storage_path('app/temp/' . Str::ulid());
        File::ensureDirectoryExists($directory);

        try {
            $name = pathinfo($this->media->file_name, PATHINFO_FILENAME);
            $source = "{$directory}/source." . pathinfo($this->media->file_name, PATHINFO_EXTENSION);
            $target = "{$directory}/processed_{$name}.wav";

            $stream = Storage::disk($this->media->disk)->readStream($this->media->getPathRelativeToRoot());

            if ($stream === null || file_put_contents($source, $stream) === false) {
                throw new RuntimeException("Could not read the recording of media {$this->media->id}.");
            }

            $converter->toSpeechWav($source, $target);

            return $this->transcriptable
                ->addMedia($target)
                ->toMediaCollection(match (true) {
                    $this->transcriptable instanceof MissionSession => MissionSession::SESSION_AUDIOS,
                    $this->transcriptable instanceof MissionQuestion => MissionQuestion::QUESTION_ANSWERS,
                    $this->transcriptable instanceof Mission => Mission::MISSION_RECORDINGS,
                    default => PRFEvent::EVENT_RECORDINGS,
                });
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
