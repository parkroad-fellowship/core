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
use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
    use Queueable {
        getRestoredPropertyValue as restoreProperty;
    }

    /**
     * Names the upload a converted recording came from, so a retry reuses it.
     */
    public const SOURCE_MEDIA_UUID = 'source_media_uuid';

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

        $uploadedTo = $this->transcriptable;
        // A retry picks up the audio and transcript an earlier attempt already made for this upload.
        $audio = $this->convertedAudio() ?? $this->convert($converter);
        // The owner is settled under the session's lock, so it cannot be removed under the write.
        $transcript = DB::transaction(function () use ($audio, $uploadedTo): Transcript {
            // Not the same when the session was removed while the upload waited.
            $transcriptable = $this->transcriptable = $this->owner();

            // A removal made while the audio was being stored missed this file.
            if (
                $transcriptable instanceof Mission
                && $audio->getAttribute('model_type') !== $transcriptable->getMorphClass()
            ) {
                $audio->forceFill([
                    'model_type' => $transcriptable->getMorphClass(),
                    'model_id' => $transcriptable->id,
                    'collection_name' => Mission::MISSION_RECORDINGS,
                ])->save();
            }

            return Transcript::query()->firstOrCreate(['media_id' => $audio->id], [
                'mission_session_id' => $transcriptable instanceof MissionSession ? $transcriptable->id : null,
                'transcriptable_id' => $transcriptable->id,
                'transcriptable_type' => match (true) {
                    $transcriptable instanceof MissionSession => PRFMorphType::MISSION_SESSION,
                    $transcriptable instanceof MissionQuestion => PRFMorphType::MISSION_QUESTION,
                    $transcriptable instanceof Mission => PRFMorphType::MISSION,
                    default => PRFMorphType::EVENT,
                },
                'status' => PRFTranscriptionStatus::NOT_STARTED,
                'recorded_at' => $this->recordedAt === null
                    ? null
                    : Carbon::parse($this->recordedAt)->setTimezone(config()->string('app.timezone')),
                'duration_seconds' => $this->durationSeconds,
                // As for any recording a removed session gives back: the session filler leaves it.
                'linked_by_person_at' => $transcriptable === $uploadedTo ? null : now(),
            ]);
        });

        if ($transcript->submitted_at === null) {
            SubmitTranscriptionJob::dispatch($transcript);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Audio conversion failed', [
            'media' => $this->media->id,
            'transcriptable' => $this->transcriptable->ulid,
            'error' => $exception->getMessage(),
        ]);

        // Attaching the upload again may then start it over; see HandlesMedia::transcribeOnce().
        $this->media->newQuery()->find($this->media->id)?->forgetCustomProperty('transcription_dispatched')->save();
    }

    /**
     * A force deleted session must not fail the job before it runs; handle() finds the mission.
     *
     * @param  mixed  $value
     * @return mixed
     */
    protected function getRestoredPropertyValue($value)
    {
        try {
            return $this->restoreProperty($value);
        } catch (ModelNotFoundException $exception) {
            if (!$value instanceof ModelIdentifier || $value->class !== MissionSession::class) {
                throw $exception;
            }

            return new MissionSession()->forceFill(['id' => $value->id]);
        }
    }

    /**
     * The mission, in place of a session removed since the upload.
     */
    private function owner(): MissionSession|MissionQuestion|PRFEvent|Mission
    {
        $owner = $this->transcriptable;

        // Locked for as long as the caller's transaction, if it has one.
        if (
            !$owner instanceof MissionSession
            || MissionSession::query()->whereKey($owner->id)->lockForUpdate()->value('id') !== null
        ) {
            return $owner;
        }

        // Removing the session moved its files to the mission.
        $mission = $this->media->refresh()->model;

        return $mission instanceof Mission ? $mission : Mission::query()->findOrFail($owner->mission_id);
    }

    /**
     * Looked up by upload, not owner: removing a session moves its files to the mission.
     */
    private function convertedAudio(): ?Media
    {
        return $this->media
            ->newQuery()
            ->where('custom_properties->' . self::SOURCE_MEDIA_UUID, $this->media->uuid)
            ->first();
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

            // Asked after the slow part, to catch a removal made during it.
            $this->transcriptable = $this->owner();

            return $this->transcriptable
                ->addMedia($target)
                ->withCustomProperties([self::SOURCE_MEDIA_UUID => $this->media->uuid])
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
