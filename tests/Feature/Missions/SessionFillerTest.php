<?php

use App\Contracts\Services\AIServiceInterface;
use App\Enums\PRFFeature;
use App\Enums\PRFMorphType;
use App\Enums\PRFSessionSource;
use App\Enums\PRFTranscriptionStatus;
use App\Events\MissionSession\SessionsFilledByAI;
use App\Jobs\DebriefNote\CreateJob;
use App\Jobs\MissionSession\FillFromNotesJob;
use App\Jobs\MissionSession\UpdateJob;
use App\Models\AppSetting;
use App\Models\ClassGroup;
use App\Models\DebriefNote;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\Speaker;
use App\Models\Transcript;
use App\Services\Missions\SessionFiller;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    new RolesAndPermissionsSeeder()->run();
    config(['media-library.disk_name' => 'public']);
    Storage::fake('public');
    // The observers of the models made here queue jobs of their own.
    Queue::fake();

    fillerSwitch(true);
    $this->mission = Mission::factory()->create(['start_date' => '2026-12-15', 'end_date' => '2026-12-15']);
    DebriefNote::factory()->create(['mission_id' => $this->mission->id, 'note' => 'Form one heard about purpose.']);
    $this->classGroup = ClassGroup::factory()->create();
});

function fillerSwitch(bool $on): void
{
    AppSetting::set('feature.' . PRFFeature::AI_SESSION_FILLER->value, $on ? '1' : '0', 'features', 'boolean');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function proposedSession(array $overrides = []): array
{
    return [
        'existing_session_ulid' => null,
        'class_group_ulid' => null,
        'starts_at' => '2026-12-15T09:00:00+00:00',
        'ends_at' => '2026-12-15T10:00:00+00:00',
        'facilitator_ulid' => null,
        'speaker_member_ulid' => null,
        'speaker_ulid' => null,
        'speaker_name' => null,
        'notes' => 'Purpose',
        'recording_ulids' => [],
        ...$overrides,
    ];
}

/**
 * @param  list<array<string, mixed>>  $sessions
 */
function aiAnswers(array $sessions, ?Closure $meanwhile = null): void
{
    $mock = Mockery::mock(AIServiceInterface::class);
    $mock->shouldReceive('structured')->andReturnUsing(function () use ($sessions, $meanwhile): array {
        $meanwhile?->__invoke();

        return ['sessions' => $sessions];
    });
    app()->instance(AIServiceInterface::class, $mock);
}

function fillSessions(Mission $mission): void
{
    new FillFromNotesJob($mission)->handle(app(SessionFiller::class));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function sessionOf(Mission $mission, array $attributes = []): MissionSession
{
    return MissionSession::factory()->create([
        'mission_id' => $mission->id,
        'class_group_id' => null,
        'speaker_id' => null,
        'starts_at' => '2026-12-15 09:00:00',
        'ends_at' => '2026-12-15 10:00:00',
        'notes' => 'Old',
        'source' => PRFSessionSource::AI,
        ...$attributes,
    ]);
}

it('does nothing when the switch is off', function () {
    fillerSwitch(false);
    $this->mock(AIServiceInterface::class)->shouldNotReceive('structured');

    new CreateJob(['mission_ulid' => $this->mission->ulid, 'note' => 'More.'])->handle();
    fillSessions($this->mission);

    Queue::assertNotPushed(FillFromNotesJob::class);
    expect(MissionSession::query()->count())->toBe(0);
});

it('queues one run for a burst of notes', function () {
    foreach (['One', 'Two', 'Three'] as $note) {
        new CreateJob(['mission_ulid' => $this->mission->ulid, 'note' => $note])->handle();
    }

    Queue::assertPushed(FillFromNotesJob::class, 1);
    Queue::assertPushed(FillFromNotesJob::class, fn(FillFromNotesJob $job): bool => $job->delay === 120);
});

it('replaces AI sessions no person has edited', function () {
    $old = sessionOf($this->mission);
    aiAnswers([proposedSession(['notes' => 'New'])]);

    fillSessions($this->mission);

    expect(MissionSession::withTrashed()->whereKey($old->id)->exists())
        ->toBeFalse()
        ->and(MissionSession::query()->sole()->notes)
        ->toBe('New')
        ->and(MissionSession::query()->sole()->source)
        ->toBe(PRFSessionSource::AI);
});

it('never changes or duplicates a session a person made or edited', function (array $owner) {
    $session = sessionOf($this->mission, $owner);
    aiAnswers([proposedSession(['notes' => 'AI version'])]);

    fillSessions($this->mission);

    expect(MissionSession::query()->sole()->id)->toBe($session->id)->and($session->refresh()->notes)->toBe('Old');
})->with([
    'made by a person' => [['source' => PRFSessionSource::PERSON]],
    'edited by a person' => [['edited_by_person_at' => '2026-12-13 08:00:00']],
]);

it('leaves alone a session edited while the model was thinking', function () {
    $session = sessionOf($this->mission);
    aiAnswers([proposedSession(['notes' => 'AI version'])], fn() => $session->update([
        'notes' => 'Mine',
        'source' => PRFSessionSource::PERSON,
        'edited_by_person_at' => now(),
    ]));

    fillSessions($this->mission);

    expect(MissionSession::query()->sole()->id)->toBe($session->id)->and($session->refresh()->notes)->toBe('Mine');
});

it('does not bring back a session a person deleted', function () {
    sessionOf($this->mission)->delete();
    aiAnswers([proposedSession()]);

    fillSessions($this->mission);

    expect(MissionSession::query()->count())->toBe(0);
});

it('leaves a field empty when the notes do not support it', function () {
    aiAnswers([proposedSession(['notes' => null])]);

    fillSessions($this->mission);

    $session = MissionSession::query()->sole();

    expect([
        $session->class_group_id,
        $session->facilitator_id,
        $session->speaker_id,
        $session->external_speaker_id,
        $session->notes,
    ])->each->toBeNull();
});

it('creates an unmatched speaker marked as made by AI, with no phone', function () {
    aiAnswers([proposedSession(['speaker_name' => 'Jane Wanjiku'])]);

    fillSessions($this->mission);

    $speaker = Speaker::query()->sole();

    expect($speaker->name)
        ->toBe('Jane Wanjiku')
        ->and((bool) $speaker->created_by_ai)
        ->toBeTrue()
        ->and($speaker->phone_number)
        ->toBeNull()
        ->and(MissionSession::query()->sole()->external_speaker_id)
        ->toBe($speaker->id);
});

it('links unlinked recordings to the session they match and never moves one a person linked', function () {
    $session = sessionOf($this->mission, ['source' => PRFSessionSource::PERSON]);
    $loose = Transcript::factory()->succeeded()->forMission($this->mission)->create();
    $unlinkedByPerson = Transcript::factory()
        ->succeeded()
        ->forMission($this->mission)
        ->create(['linked_by_person_at' => now()]);
    aiAnswers([
        proposedSession([
            'existing_session_ulid' => $session->ulid,
            'recording_ulids' => [$loose->ulid, $unlinkedByPerson->ulid],
        ]),
    ]);

    fillSessions($this->mission);

    expect($loose->refresh()->mission_session_id)
        ->toBe($session->id)
        ->and($loose->linked_by_person_at)
        ->toBeNull()
        ->and($unlinkedByPerson->refresh()->mission_session_id)
        ->toBeNull()
        ->and($session->refresh()->notes)
        ->toBe('Old');
});

it('keeps an AI session a person linked a recording to', function () {
    $session = sessionOf($this->mission);
    $recording = Transcript::factory()->succeeded()->forMission($this->mission)->create();
    $recording->update([
        'mission_session_id' => $session->id,
        'transcriptable_id' => $session->id,
        'transcriptable_type' => PRFMorphType::MISSION_SESSION,
        'linked_by_person_at' => now(),
    ]);
    aiAnswers([proposedSession(['notes' => 'AI version'])]);

    fillSessions($this->mission);

    expect(MissionSession::query()->sole()->id)
        ->toBe($session->id)
        ->and($recording->refresh()->mission_session_id)
        ->toBe($session->id);
});

it('writes nothing when the AI call fails, and lets the queue see the failure', function () {
    $old = sessionOf($this->mission);
    $this->mock(AIServiceInterface::class)->shouldReceive('structured')->andThrow(new RuntimeException('Timed out'));

    expect(fn() => fillSessions($this->mission))->toThrow(RuntimeException::class, 'Timed out');

    expect(MissionSession::query()->sole()->id)->toBe($old->id)->and(Speaker::query()->count())->toBe(0);
});

it('keeps the last AI sessions when no proposal can be placed', function () {
    sessionOf($this->mission, ['source' => PRFSessionSource::PERSON]);
    $previous = sessionOf($this->mission, [
        'starts_at' => '2026-12-15 11:00:00',
        'ends_at' => '2026-12-15 12:00:00',
    ]);
    // Clashes with the person's session and names no class, so it has nowhere to go.
    aiAnswers([proposedSession()]);

    fillSessions($this->mission);

    expect(MissionSession::query()->whereKey($previous->id)->exists())->toBeTrue();
});

it('runs one fill at a time per mission', function () {
    $overlap = collect(new FillFromNotesJob($this->mission)->middleware())
        ->first(fn(object $middleware): bool => $middleware instanceof WithoutOverlapping);

    expect($overlap)
        ->toBeInstanceOf(WithoutOverlapping::class)
        ->and($overlap->key)
        ->toBe((string) $this->mission->id)
        ->and($overlap->expiresAfter)
        ->toBeGreaterThan(540)
        ->and($overlap->releaseAfter)
        ->not->toBeNull();
});

it('raises SessionsFilledByAI only when something changed', function () {
    Event::fake([SessionsFilledByAI::class]);
    aiAnswers([proposedSession(['class_group_ulid' => $this->classGroup->ulid])]);

    fillSessions($this->mission);
    $first = MissionSession::query()->sole();
    fillSessions($this->mission);

    expect(MissionSession::query()->sole()->id)->toBe($first->id);
    Event::assertDispatchedTimes(SessionsFilledByAI::class, 1);
});

it('keeps the ulid of a revised session, so a person\'s edit still reaches it', function () {
    $session = sessionOf($this->mission);
    aiAnswers([
        proposedSession([
            'existing_session_ulid' => $session->ulid,
            'starts_at' => '2026-12-15T11:00:00+00:00',
            'ends_at' => '2026-12-15T12:00:00+00:00',
        ]),
    ]);

    fillSessions($this->mission);

    new UpdateJob([
        'mission_ulid' => $this->mission->ulid,
        'starts_at' => '2026-12-15 11:00:00',
        'ends_at' => '2026-12-15 12:00:00',
        'notes' => 'Mine',
    ], $session->ulid)->handle();

    expect(MissionSession::query()->sole()->id)
        ->toBe($session->id)
        ->and($session->refresh()->source)
        ->toBe(PRFSessionSource::PERSON)
        ->and($session->edited_by_person_at)
        ->not->toBeNull();
});

it('rewords notes without raising SessionsFilledByAI', function () {
    Event::fake([SessionsFilledByAI::class]);
    $session = sessionOf($this->mission, ['facilitator_id' => null]);
    aiAnswers([proposedSession(['existing_session_ulid' => $session->ulid, 'notes' => 'Said better'])]);

    fillSessions($this->mission);

    expect($session->refresh()->notes)->toBe('Said better');
    Event::assertNotDispatched(SessionsFilledByAI::class);
});

it('takes one of two identical proposals', function () {
    aiAnswers([proposedSession(), proposedSession(['notes' => 'Again'])]);

    fillSessions($this->mission);

    expect(MissionSession::query()->count())->toBe(1);
});

it('refuses a time without an offset or far from the mission', function (string $startsAt) {
    aiAnswers([proposedSession(['starts_at' => $startsAt])]);

    fillSessions($this->mission);

    expect(MissionSession::query()->count())->toBe(0);
})->with(['2026-12-15 09:00', '2025-12-15T09:00:00+00:00']);

it('does not write again a session removed while the model was thinking', function () {
    $session = sessionOf($this->mission);
    aiAnswers(
        [
            proposedSession([
                'existing_session_ulid' => $session->ulid,
                'starts_at' => '2026-12-15T14:00:00+00:00',
                'ends_at' => '2026-12-15T15:00:00+00:00',
            ]),
        ],
        fn() => $session->delete(),
    );

    fillSessions($this->mission);

    expect(MissionSession::query()->count())->toBe(0);
});

it('drops an answer made from a transcript that was sent again meanwhile', function () {
    $recording = Transcript::factory()->create([
        'transcriptable_type' => PRFMorphType::MISSION,
        'transcriptable_id' => $this->mission->id,
        'mission_session_id' => null,
        'status' => PRFTranscriptionStatus::SUCCEEDED,
        'transcription_content' => 'Old words.',
        'transcription_status_url' => 'https://speech.test/first',
    ]);
    aiAnswers([proposedSession()], fn() => $recording->update([
        'status' => PRFTranscriptionStatus::NOT_STARTED,
        'transcription_status_url' => 'https://speech.test/second',
    ]));

    fillSessions($this->mission);

    expect(MissionSession::query()->count())->toBe(0);
});
