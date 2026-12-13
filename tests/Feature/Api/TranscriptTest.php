<?php

use App\Enums\PRFMorphType;
use App\Enums\PRFTranscriptionStatus;
use App\Events\Transcript\TranscriptSucceeded;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\Transcript;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    new RolesAndPermissionsSeeder()->run();
    Storage::fake(config()->string('media-library.disk_name'));
});

describe('index', function () {
    it('grants transcripts to non-admin roles that hold the transcript permission', function () {
        actingAsTenantUser(['missions secretary'])->getJson(route('api.transcripts.index'))->assertOk();
    });
});

describe('succeeding', function () {
    it('announces a transcript that succeeds', function () {
        Event::fake([TranscriptSucceeded::class]);
        $transcript = Transcript::factory()->create();

        $transcript->update(['status' => PRFTranscriptionStatus::SUCCEEDED]);
        $transcript->save();

        Event::assertDispatchedTimes(TranscriptSucceeded::class, 1);
    });
});

function transcriptWithText(): Transcript
{
    $transcript = Transcript::factory()->succeeded()->create();
    $media = $transcript
        ->transcriptable
        ->addMediaFromString('Speaker 1: Good morning.')
        ->usingFileName("{$transcript->ulid}.txt")
        ->toMediaCollection(Transcript::TRANSCRIPT_TEXT);
    $transcript->update(['text_media_id' => $media->id]);

    return $transcript;
}

describe('share links', function () {
    it('exposes stable links to the audio and the transcript', function () {
        $transcript = transcriptWithText();

        $data = actingAsTenantUser()
            ->getJson(route('api.transcripts.show', $transcript->ulid))
            ->assertOk()
            ->assertJsonMissingPath('data.transcription_status_url')
            ->json('data');

        expect($data['audio_url'])
            ->toContain('signature=')
            ->not->toContain('expires=')->and($data['transcript_url'])->toContain('signature=')
            ->not->toContain('expires=')->and($data['transcription_content_url'])->toBe($data['transcript_url']);
    });

    it('has no transcript link before there is a transcript', function () {
        $transcript = Transcript::factory()->create();

        expect($transcript->shareURL('text'))->toBeNull();
    });

    it('redirects a share link to the file', function (string $file) {
        $this->get(transcriptWithText()->shareURL($file))->assertRedirect();
    })->with(['audio', 'text']);

    it('refuses a share link with a tampered signature', function () {
        $url = transcriptWithText()->shareURL('text');

        $this->get(str_replace('/text?', '/audio?', $url))->assertForbidden();
    });

    it("returns not found for a deleted transcript's link", function () {
        $transcript = transcriptWithText();
        $url = $transcript->shareURL('text');
        $transcript->delete();

        $this->get($url)->assertNotFound();
    });

    it('keeps a link working once the recorded session is deleted', function () {
        $transcript = transcriptWithText();
        $url = $transcript->shareURL('audio');
        $session = $transcript->transcriptable;
        $session->delete();

        expect($transcript->fresh()->transcriptable->is($session->mission))->toBeTrue();

        $this->get($url)->assertRedirect();
    });

    it('returns not found for a link under another tenant', function () {
        $transcript = transcriptWithText();
        $url = URL::signedRoute('transcripts.file', [
            'tenant' => createTenant()->id,
            'ulid' => $transcript->ulid,
            'file' => 'text',
        ]);

        $this->get($url)->assertNotFound();
    });
});

it('says when a recording was linked by AI', function (bool $recorded, bool $byFiller, bool $byPerson, bool $expected) {
    $transcript = Transcript::factory()->create([
        'recorded_at' => $recorded ? now() : null,
        'linked_by_person_at' => $byPerson ? now() : null,
        'linked_by_ai_at' => $byFiller ? now() : null,
    ]);

    actingAsTenantUser()
        ->getJson(route('api.transcripts.show', $transcript->ulid))
        ->assertOk()
        ->assertJsonPath('data.linked_by_ai', $expected);
})->with([
    'placed by the session filler' => [true, true, false, true],
    'placed by the session filler, with no recording time' => [false, true, false, true],
    'linked by a person' => [true, true, true, false],
    'uploaded straight onto the session' => [false, false, false, false],
]);

it('names the owner of a recording only when asked to', function () {
    $mission = Mission::factory()->create();
    $transcript = Transcript::factory()->forMission($mission)->create();

    actingAsTenantUser()
        ->getJson(route('api.transcripts.show', $transcript->ulid))
        ->assertOk()
        ->assertJsonPath('data.mission_ulid', $mission->ulid)
        ->assertJsonMissingPath('data.transcriptable');

    $this
        ->getJson(route('api.transcripts.show', [$transcript->ulid, 'include' => 'transcriptable']))
        ->assertOk()
        ->assertJsonPath('data.transcriptable.ulid', $mission->ulid);
});

it('does not call a recording still on the mission linked', function () {
    $transcript = Transcript::factory()->forMission()->create(['recorded_at' => now()]);

    actingAsTenantUser()
        ->getJson(route('api.transcripts.show', $transcript->ulid))
        ->assertOk()
        ->assertJsonPath('data.linked_by_ai', false);
});

it('returns a removed session\'s recordings to the mission', function (string $how) {
    $session = MissionSession::factory()->create();
    $transcript = Transcript::factory()->forMissionSession($session)->create();
    actingAsTenantUser();

    $session->{$how}();

    $transcript->refresh();
    expect($transcript->mission_session_id)
        ->toBeNull()
        ->and($transcript->transcriptable_type)
        ->toBe(PRFMorphType::MISSION)
        ->and($transcript->transcriptable_id)
        ->toBe($session->mission_id)
        ->and($transcript->linked_by_person_at)
        ->not
        ->toBeNull()
        ->and($transcript->media->model_id)
        ->toBe($session->mission_id)
        ->and($transcript->media->collection_name)
        ->toBe(Mission::MISSION_RECORDINGS);
})->with(['delete', 'forceDelete']);
