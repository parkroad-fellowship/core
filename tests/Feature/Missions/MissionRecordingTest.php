<?php

use App\Contracts\Services\AudioConverterInterface;
use App\Enums\PRFMorphType;
use App\Jobs\Transcript\LinkJob;
use App\Jobs\Transcript\ProcessAudioTranscriptJob;
use App\Jobs\Transcript\SubmitTranscriptionJob;
use App\Jobs\Transcript\UnlinkJob;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\Transcript;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeAudioConverter;

beforeEach(function () {
    new RolesAndPermissionsSeeder()->run();
    config(['media-library.disk_name' => 'public']);
    Storage::fake('public');
    Storage::fake('azure_tmp');
});

function missionRecording(Mission $mission): Transcript
{
    return Transcript::factory()->forMission($mission)->create();
}

it('uploads a recording against a mission and starts transcription', function () {
    Bus::fake();
    Http::fake(['*' => Http::response('audio bytes')]);
    $mission = Mission::factory()->create();

    actingAsTenantUser()->postJson(route('v2.api.missions.attach-media', $mission->ulid), [
        'media_file_storage_path' => 'uploads/recording.m4a',
        'collection' => Mission::MISSION_RECORDINGS,
        'recorded_at' => '2026-12-13T09:00:00+00:00',
        'duration_seconds' => 1800,
    ])->assertSuccessful();

    Bus::assertDispatched(
        ProcessAudioTranscriptJob::class,
        fn(ProcessAudioTranscriptJob $job) => (
            $job->transcriptable->is($mission)
            && $job->recordedAt === '2026-12-13T09:00:00+00:00'
            && $job->durationSeconds === 1800
        ),
    );
});

function registerRecording(
    Mission $mission,
    string $path = 'uploads/01jf0000000000000000000000.m4a',
): \Illuminate\Testing\TestResponse {
    return actingAsTenantUser()->postJson(route('v2.api.missions.attach-media', $mission->ulid), [
        'media_file_storage_path' => $path,
        'collection' => Mission::MISSION_RECORDINGS,
    ]);
}

it('attaches an upload once when it is registered again after the blob is gone', function () {
    Bus::fake();
    Http::fake(['*' => Http::sequence()->push('audio bytes')->push('', 404)]);
    $mission = Mission::factory()->create();

    $first = registerRecording($mission)->assertSuccessful()->json('data.uuid');
    expect($first)->toBeString()->not->toBeEmpty();
    registerRecording($mission)->assertSuccessful()->assertJsonPath('data.uuid', $first);

    expect($mission->media()->count())->toBe(1);
    Bus::assertDispatchedTimes(ProcessAudioTranscriptJob::class, 1);
});

it('does not report a picked file name as saved when its blob is missing', function () {
    Bus::fake();
    Http::fake(['*' => Http::sequence()->push('audio bytes')->push('', 404)]);
    $mission = Mission::factory()->create();

    registerRecording($mission, 'uploads/recording.m4a')->assertSuccessful();
    registerRecording($mission, 'uploads/recording.m4a')->assertServerError();

    expect($mission->media()->count())->toBe(1);
});

it('attaches a different file that has the same name', function () {
    Bus::fake();
    Http::fake(['*' => Http::sequence()->push('first talk')->push('second talk')]);
    $mission = Mission::factory()->create();

    registerRecording($mission)->assertSuccessful();
    registerRecording($mission)->assertSuccessful();

    expect($mission->media()->count())->toBe(2);
    Bus::assertDispatchedTimes(ProcessAudioTranscriptJob::class, 2);
});

it('starts transcription on a retry when the first attempt never did', function () {
    Bus::fake();
    Http::fake(['*' => Http::response('', 404)]);
    $mission = Mission::factory()->create();
    $mission
        ->addMediaFromString('audio bytes')
        ->usingFileName('01jf0000000000000000000000.m4a')
        ->withCustomProperties(['source_file_name' => '01jf0000000000000000000000.m4a'])
        ->toMediaCollection(Mission::MISSION_RECORDINGS);

    registerRecording($mission)->assertSuccessful();
    registerRecording($mission)->assertSuccessful();

    expect($mission->media()->count())->toBe(1);
    Bus::assertDispatchedTimes(ProcessAudioTranscriptJob::class, 1);
});

it('keeps when the recording started and how long it is', function () {
    Bus::fake([SubmitTranscriptionJob::class]);
    $mission = Mission::factory()->create();
    $media = $mission
        ->addMediaFromString('audio bytes')
        ->usingFileName('recording.m4a')
        ->toMediaCollection(Mission::MISSION_RECORDINGS);
    $media->update(['mime_type' => 'audio/mp4']);

    new ProcessAudioTranscriptJob($media, $mission, '2026-12-13T09:00:00+00:00', 1800)->handle(
        new FakeAudioConverter(),
    );

    $transcript = Transcript::query()->sole();

    expect($transcript->transcriptable_type)
        ->toBe(PRFMorphType::MISSION)
        ->and($transcript->mission_session_id)
        ->toBeNull()
        ->and($transcript->duration_seconds)
        ->toBe(1800)
        ->and($transcript->recorded_at?->getTimestamp())
        ->toBe(strtotime('2026-12-13T09:00:00+00:00'));
});

it('links it to a session of the same mission', function () {
    $mission = Mission::factory()->create();
    $session = MissionSession::factory()->create(['mission_id' => $mission->id]);
    $transcript = missionRecording($mission);

    actingAsTenantUser(['missions secretary'])->postJson(route('api.transcripts.link', $transcript->ulid), [
        'mission_session_ulid' => $session->ulid,
    ])->assertOk()->assertJsonPath('data.mission_session_ulid', $session->ulid)->assertJsonPath('data.mission_ulid', $mission->ulid);

    expect($transcript->refresh()->transcriptable_type)
        ->toBe(PRFMorphType::MISSION_SESSION)
        ->and($transcript->transcriptable_id)
        ->toBe($session->id)
        ->and($transcript->linked_by_person_at)
        ->not->toBeNull();
});

it('links a recording that was unlinked after it was read', function () {
    $mission = Mission::factory()->create();
    $from = MissionSession::factory()->create(['mission_id' => $mission->id]);
    $to = MissionSession::factory()->create(['mission_id' => $mission->id]);
    $stale = Transcript::factory()->forMissionSession($from)->create();

    UnlinkJob::dispatchSync(Transcript::query()->findOrFail($stale->id));
    LinkJob::dispatchSync($stale, $to->ulid);

    expect($stale->fresh()?->transcriptable_type)
        ->toBe(PRFMorphType::MISSION_SESSION)
        ->and($stale->fresh()?->transcriptable_id)
        ->toBe($to->id)
        ->and($stale->fresh()?->mission_session_id)
        ->toBe($to->id);
});

it('refuses a session of another mission', function () {
    $mission = Mission::factory()->create();
    $session = MissionSession::factory()->create(['mission_id' => Mission::factory()->create()->id]);
    $transcript = missionRecording($mission);

    actingAsTenantUser()->postJson(route('api.transcripts.link', $transcript->ulid), [
        'mission_session_ulid' => $session->ulid,
    ])->assertUnprocessable()->assertJsonValidationErrors('mission_session_ulid');

    expect($transcript->refresh()->mission_session_id)->toBeNull();
});

it('refuses a link with no session', function () {
    $transcript = missionRecording(Mission::factory()->create());

    actingAsTenantUser()->postJson(route('api.transcripts.link', $transcript->ulid), [])->assertUnprocessable();
});

it('unlinks it', function () {
    $mission = Mission::factory()->create();
    $session = MissionSession::factory()->create(['mission_id' => $mission->id]);
    $transcript = Transcript::factory()->forMissionSession($session)->create();

    actingAsTenantUser(['missions secretary'])
        ->deleteJson(route('api.transcripts.unlink', $transcript->ulid))
        ->assertOk()
        ->assertJsonPath('data.mission_session_ulid', null)
        ->assertJsonPath('data.mission_ulid', $mission->ulid);

    expect($transcript->refresh()->transcriptable_type)
        ->toBe(PRFMorphType::MISSION)
        ->and($transcript->transcriptable_id)
        ->toBe($mission->id);
});

it("lists a mission's unlinked recordings", function () {
    $mission = Mission::factory()->create();
    $unlinked = missionRecording($mission);
    Transcript::factory()
        ->forMissionSession(MissionSession::factory()->create(['mission_id' => $mission->id]))
        ->create();

    actingAsTenantUser()
        ->getJson(route('api.missions.show', ['ulid' => $mission->ulid, 'include' => 'unlinkedRecordings']))
        ->assertOk()
        ->assertJsonCount(1, 'data.unlinked_recordings')
        ->assertJsonPath('data.unlinked_recordings.0.ulid', $unlinked->ulid)
        ->assertJsonPath('data.unlinked_recordings.0.mission_ulid', $mission->ulid);
});

it('leaves a recording moved elsewhere alone when its old session is removed', function () {
    $mission = Mission::factory()->create();
    [$removed, $kept] = MissionSession::factory()->count(2)->create(['mission_id' => $mission->id])->all();
    $transcript = Transcript::factory()->create([
        'mission_session_id' => $kept->id,
        'transcriptable_id' => $kept->id,
        'transcriptable_type' => PRFMorphType::MISSION_SESSION,
    ]);

    // As the observer calls it, having listed the recording before it was moved.
    UnlinkJob::dispatchSync($transcript, $removed->id);

    expect($transcript->refresh()->mission_session_id)->toBe($kept->id);
});
