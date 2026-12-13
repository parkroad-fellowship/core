<?php

use App\Contracts\Services\AudioConverterInterface;
use App\Contracts\Services\SpeechToTextServiceInterface;
use App\Enums\PRFMorphType;
use App\Enums\PRFTranscriptionStatus;
use App\Jobs\Transcript\PollTranscriptStatusJob;
use App\Jobs\Transcript\ProcessAudioTranscriptJob;
use App\Jobs\Transcript\SubmitTranscriptionJob;
use App\Models\Media;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\Transcript;
use App\Services\SpeechToText\SpeechTranscriptParser;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fakes\FakeAudioConverter;

const SPEECH_JOB = 'https://westeurope.api.cognitive.microsoft.com/speechtotext/v3.2/transcriptions/abc';

beforeEach(function () {
    new RolesAndPermissionsSeeder()->run();
    config(['media-library.disk_name' => 'public']);
    Storage::fake('public');
    config([
        'prf.app.azure_speech.subscription_key' => 'azure-test-key',
        'prf.app.azure_speech.region' => 'westeurope',
    ]);
    Http::preventStrayRequests();
    app()->instance(AudioConverterInterface::class, new FakeAudioConverter());
});

function uploadedRecording(MissionSession $session): Media
{
    /** @var Media $media */
    $media = $session
        ->addMediaFromString('audio bytes')
        ->usingFileName('recording.m4a')
        ->toMediaCollection(MissionSession::SESSION_AUDIOS);

    $media->update(['mime_type' => 'audio/mp4']);

    return $media;
}

function runProcessing(Media $media, MissionSession $session): void
{
    app()->call([new ProcessAudioTranscriptJob($media, $session), 'handle']);
}

function submittedTranscript(array $attributes = []): Transcript
{
    return Transcript::factory()->create([
        'transcription_status_url' => SPEECH_JOB,
        'submitted_at' => now(),
        ...$attributes,
    ]);
}

function poll(Transcript $transcript): void
{
    app()->call([new PollTranscriptStatusJob($transcript), 'handle']);
}

/**
 * @param  array<string, mixed>  $properties
 */
function fakeSpeechStatus(string $status, array $properties = []): void
{
    Http::fake([SPEECH_JOB => Http::response([
        'status' => $status,
        'properties' => $properties,
        'links' => ['files' => SPEECH_JOB . '/files'],
    ])]);
}

function fakeSucceededSpeech(?string $result = null): void
{
    Http::fake([
        SPEECH_JOB . '/files' => Http::response([
            'values' => [
                ['kind' => 'TranscriptionReport', 'links' => ['contentUrl' => 'https://results.test/report.json']],
                ['kind' => 'Transcription', 'links' => ['contentUrl' => 'https://results.test/content.json']],
            ],
        ]),
        'results.test/content.json' => Http::response(
            $result ?? (string) file_get_contents(base_path('tests/Fixtures/speech/transcription.json')),
            200,
            ['Content-Type' => 'application/json'],
        ),
        SPEECH_JOB => Http::sequence()
            ->push(['status' => 'Succeeded', 'links' => ['files' => SPEECH_JOB . '/files']])
            ->push(null, 204),
    ]);
}

describe('converting', function () {
    it('converts an upload and queues its submission', function () {
        Queue::fake([SubmitTranscriptionJob::class]);
        $session = MissionSession::factory()->create();
        $upload = uploadedRecording($session);

        runProcessing($upload, $session);

        $transcript = Transcript::query()->sole();
        expect($transcript->status)
            ->toBe(PRFTranscriptionStatus::NOT_STARTED)
            ->and($transcript->media_id)
            ->not
            ->toBe($upload->id)
            ->and($transcript->media?->file_name)
            ->toEndWith('.wav');
        Queue::assertPushed(SubmitTranscriptionJob::class);
    });

    it('converts two uploads with the same file name independently', function () {
        Queue::fake([SubmitTranscriptionJob::class]);
        $session = MissionSession::factory()->create();

        runProcessing(uploadedRecording($session), $session);
        runProcessing(uploadedRecording($session), $session);

        expect(Transcript::query()->pluck('media_id')->unique())
            ->toHaveCount(2)
            ->and(glob(storage_path('app/temp') . '/*', GLOB_ONLYDIR))
            ->toBe([]);
    });

    it('reuses the audio and transcript of an earlier attempt at the same upload', function () {
        Queue::fake([SubmitTranscriptionJob::class]);
        $session = MissionSession::factory()->create();
        $upload = uploadedRecording($session);

        runProcessing($upload, $session);
        runProcessing($upload, $session);

        expect(Transcript::query()->count())->toBe(1)->and($session->media()->count())->toBe(2);
    });

    it('does not submit a transcript again once it has been submitted', function () {
        Queue::fake([SubmitTranscriptionJob::class]);
        $session = MissionSession::factory()->create();
        $upload = uploadedRecording($session);

        runProcessing($upload, $session);
        Transcript::query()->sole()->update(['submitted_at' => now()]);
        runProcessing($upload, $session);

        Queue::assertPushedTimes(SubmitTranscriptionJob::class, 1);
    });

    it('lets an upload be sent for transcription again after conversion gives up', function () {
        $session = MissionSession::factory()->create();
        $upload = uploadedRecording($session);
        $upload->setCustomProperty('transcription_dispatched', true)->save();

        new ProcessAudioTranscriptJob($upload, $session)->failed(new RuntimeException('Conversion failed.'));

        expect($upload->fresh()?->hasCustomProperty('transcription_dispatched'))->toBeFalse();
    });

    it('removes its temp files when conversion fails', function () {
        app()->instance(AudioConverterInterface::class, new FakeAudioConverter(failing: true));
        $session = MissionSession::factory()->create();
        $upload = uploadedRecording($session);

        expect(fn() => runProcessing($upload, $session))
            ->toThrow(RuntimeException::class)
            ->and(glob(storage_path('app/temp') . '/*', GLOB_ONLYDIR))
            ->toBe([]);
    });
});

describe('submitting', function () {
    it('submits a transcript and starts polling', function () {
        Queue::fake([PollTranscriptStatusJob::class]);
        Http::fake(['westeurope.api.cognitive.microsoft.com/*' => Http::response([
            'self' => SPEECH_JOB,
            'status' => 'NotStarted',
        ], 201)]);
        $transcript = Transcript::factory()->create();

        app()->call([new SubmitTranscriptionJob($transcript), 'handle']);

        expect($transcript->refresh()->submitted_at)
            ->not
            ->toBeNull()
            ->and($transcript->status)
            ->toBe(PRFTranscriptionStatus::NOT_STARTED)
            ->and($transcript->transcription_status_url)
            ->toBe(SPEECH_JOB);
        Queue::assertPushed(PollTranscriptStatusJob::class, fn($job) => $job->delay !== null);
        Http::assertSent(fn($request) => $request['contentUrls'][0] === $transcript->media?->getUrl());
    });

    it('sends Azure storage audio as a link that outlives the polling cap', function () {
        $this->freezeTime();
        config(['media-library.disk_name' => 'azure']);
        Storage::fake('azure');
        Queue::fake([PollTranscriptStatusJob::class]);
        Http::fake(['westeurope.api.cognitive.microsoft.com/*' => Http::response([
            'self' => SPEECH_JOB,
            'status' => 'NotStarted',
        ], 201)]);
        $transcript = Transcript::factory()->create();

        app()->call([new SubmitTranscriptionJob($transcript), 'handle']);

        Http::assertSent(fn($request) => Str::contains(
            $request['contentUrls'][0],
            'expiration=' . now()->addHours(12)->getTimestamp(),
        ));
    });

    it('releases the submit job while Speech is paused', function () {
        Http::fake(['westeurope.api.cognitive.microsoft.com/*' => Http::response(['error' => [
            'code' => 'Forbidden',
            'message' => 'Public access is disabled.',
        ]], 403)]);
        $transcript = Transcript::factory()->create();
        $job = new SubmitTranscriptionJob($transcript)->withFakeQueueInteractions();

        $job->middleware()[0]->handle($job, fn($job) => app()->call([$job, 'handle']));

        $job->assertReleased();
        expect($transcript->refresh()->status)->toBe(PRFTranscriptionStatus::NOT_STARTED);
    });

    it('marks the transcript failed when submitting gives up', function () {
        $transcript = Transcript::factory()->create();

        new SubmitTranscriptionJob($transcript)->failed(new RuntimeException('Azure said no.'));

        expect($transcript->refresh()->status)
            ->toBe(PRFTranscriptionStatus::FAILED)
            ->and($transcript->error)
            ->toBe('Azure said no.');
    });
});

describe('polling', function () {
    it('keeps polling while Azure has not started', function () {
        Queue::fake([PollTranscriptStatusJob::class]);
        fakeSpeechStatus('NotStarted');
        $transcript = submittedTranscript();

        poll($transcript);

        expect($transcript->refresh()->status)->toBe(PRFTranscriptionStatus::NOT_STARTED);
        Queue::assertPushed(PollTranscriptStatusJob::class);
    });

    it('releases its unique lock before it runs, so it can queue the next check', function () {
        expect(new PollTranscriptStatusJob(submittedTranscript()))
            ->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
    });

    it('fails a transcript Azure has not finished after six hours', function () {
        Queue::fake([PollTranscriptStatusJob::class]);
        fakeSpeechStatus('Running');
        $transcript = submittedTranscript(['submitted_at' => now()->subHours(7)]);

        poll($transcript);

        expect($transcript->refresh()->status)
            ->toBe(PRFTranscriptionStatus::FAILED)
            ->and($transcript->error)
            ->toContain('6 hours');
        Queue::assertNothingPushed();
    });

    it('stores a succeeded result even after a long pause', function () {
        fakeSucceededSpeech();
        $transcript = submittedTranscript(['submitted_at' => now()->subDays(3)]);

        poll($transcript);

        expect($transcript->refresh()->status)->toBe(PRFTranscriptionStatus::SUCCEEDED);
    });

    it('stores the transcription file and not the report file', function () {
        fakeSucceededSpeech();
        $transcript = submittedTranscript();
        $expected = new SpeechTranscriptParser()->parse(json_decode(
            (string) file_get_contents(base_path('tests/Fixtures/speech/transcription.json')),
            true,
        ));

        poll($transcript);

        $transcript->refresh();
        expect($transcript->transcription_content)
            ->toBe($expected->text)
            ->and($transcript->textFile?->file_name)
            ->toBe("{$transcript->ulid}.txt")
            ->and($transcript->textFile?->collection_name)
            ->toBe(Transcript::TRANSCRIPT_TEXT)
            ->and($transcript->speaker_count)
            ->toBe(2)
            ->and($transcript->phrases)
            ->toHaveCount(5);
        Http::assertNotSent(fn($request) => Str::contains($request->url(), 'report.json'));
        Http::assertSent(fn($request) => $request->method() === 'DELETE' && $request->url() === SPEECH_JOB);
    });

    it('succeeds with no content when no speech was detected', function () {
        fakeSucceededSpeech('{"recognizedPhrases": []}');
        $transcript = submittedTranscript();

        poll($transcript);

        expect($transcript->refresh()->status)
            ->toBe(PRFTranscriptionStatus::SUCCEEDED)
            ->and($transcript->transcription_content)
            ->toBe('');
    });

    it('records Azure\'s reason when a transcription fails', function () {
        fakeSpeechStatus('Failed', ['error' => ['message' => 'Invalid audio']]);
        $transcript = submittedTranscript();

        poll($transcript);

        expect($transcript->refresh()->status)
            ->toBe(PRFTranscriptionStatus::FAILED)
            ->and($transcript->error)
            ->toBe('Invalid audio');
    });
});

it('keeps the original upload with the mission when its session is removed', function () {
    actingAsTenantUser();
    Queue::fake();
    $session = MissionSession::factory()->create();
    $original = uploadedRecording($session);
    runProcessing($original, $session);

    $session->forceDelete();

    expect($original->fresh()->model_id)
        ->toBe($session->mission_id)
        ->and($original->fresh()->collection_name)
        ->toBe(MissionSession::SESSION_AUDIOS)
        ->and(Transcript::query()->sole()->media->collection_name)
        ->toBe(Mission::MISSION_RECORDINGS);
    Storage::disk('public')->assertExists($original->fresh()->getPathRelativeToRoot());
});

it('sends a queued upload to the mission when its session is removed first', function (string $how) {
    actingAsTenantUser();
    Queue::fake();
    $session = MissionSession::factory()->create();
    $original = uploadedRecording($session);
    $queued = serialize(new ProcessAudioTranscriptJob($original, $session));

    $session->{$how}();
    app()->call([unserialize($queued), 'handle']);

    $transcript = Transcript::query()->sole();
    expect($transcript->transcriptable_type)
        ->toBe(PRFMorphType::MISSION)
        ->and($transcript->transcriptable_id)
        ->toBe($session->mission_id)
        ->and($transcript->mission_session_id)
        ->toBeNull()
        ->and($transcript->linked_by_person_at)
        ->not
        ->toBeNull()
        ->and($transcript->media->model_id)
        ->toBe($session->mission_id);
})->with(['delete', 'forceDelete']);

it('keeps converted audio among the mission recordings when the session is removed before its transcript', function (
    string $how,
) {
    actingAsTenantUser();
    Queue::fake();
    $session = MissionSession::factory()->create();
    $original = uploadedRecording($session);
    // An earlier attempt stored the converted audio and stopped before making the transcript.
    $audio = $session
        ->addMediaFromString('wav bytes')
        ->usingFileName('processed_recording.wav')
        ->withCustomProperties([ProcessAudioTranscriptJob::SOURCE_MEDIA_UUID => $original->uuid])
        ->toMediaCollection(MissionSession::SESSION_AUDIOS);
    $queued = serialize(new ProcessAudioTranscriptJob($original, $session));

    $session->{$how}();
    app()->call([unserialize($queued), 'handle']);

    expect($audio->fresh()->model_id)
        ->toBe($session->mission_id)
        ->and($audio->fresh()->collection_name)
        ->toBe(Mission::MISSION_RECORDINGS)
        ->and(Transcript::query()->sole()->media_id)
        ->toBe($audio->id);
})->with(['delete', 'forceDelete']);

it('ignores the answer of an Azure request that has since been replaced', function () {
    fakeSucceededSpeech();
    $transcript = submittedTranscript();
    $stale = Transcript::query()->findOrFail($transcript->id);
    $transcript->update(['transcription_status_url' => SPEECH_JOB . '-again']);

    app()->call([new PollTranscriptStatusJob($stale), 'handle']);

    expect($transcript->refresh()->status)
        ->not
        ->toBe(PRFTranscriptionStatus::SUCCEEDED)
        ->and($transcript->transcription_content)
        ->toBeNull();
});

it('does not let a replaced Azure request fail the transcript', function () {
    $transcript = submittedTranscript();
    $job = new PollTranscriptStatusJob($transcript);
    Transcript::query()
        ->findOrFail($transcript->id)
        ->update(['transcription_status_url' => SPEECH_JOB . '-again']);

    $job->failed(new RuntimeException('Gave up.'));

    expect($transcript->refresh()->status)->not->toBe(PRFTranscriptionStatus::FAILED);
});
