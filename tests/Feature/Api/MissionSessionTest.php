<?php

use App\Enums\PRFInstitutionType;
use App\Enums\PRFSessionSource;
use App\Models\ClassGroup;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\Speaker;
use App\States\Mission\Approved;
use Database\Factories\MissionSessionFactory;
use Illuminate\Support\Facades\Artisan;

it('returns a list of mission sessions', function () {
    // Setup
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder']);

    // Act
    $response = actingAsTenantUser()->get(route('api.mission-sessions.index', [
        'include' => 'facilitator,speaker,classGroup,transcripts.media',
    ]));

    // Assert
    $response
        ->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'entity',
                    'ulid',
                    'starts_at',
                    'ends_at',
                    'notes',
                    'facilitator' => [
                        'entity',
                        'ulid',
                        'first_name',
                        'last_name',
                    ],
                    'speaker' => [
                        'entity',
                        'ulid',
                        'first_name',
                        'last_name',
                    ],
                    'class_group' => [
                        'entity',
                        'ulid',
                        'name',
                    ],
                    'transcripts' => [
                        '*' => [
                            'entity',
                            'media' => [
                                'entity',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
});

it('returns a single mission session', function () {
    // Setup
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder']);
    $missionSession = MissionSession::first();

    // Act
    $response = actingAsTenantUser()->get(route('api.mission-sessions.show', [
        'ulid' => $missionSession->ulid,
        'include' => 'facilitator,speaker,classGroup,transcripts.media',
    ]));

    // Assert
    $response
        ->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'entity',
                'ulid',
                'starts_at',
                'ends_at',
                'notes',
                'facilitator' => [
                    'entity',
                    'ulid',
                    'first_name',
                    'last_name',
                ],
                'speaker' => [
                    'entity',
                    'ulid',
                    'first_name',
                    'last_name',
                ],
                'class_group' => [
                    'entity',
                    'ulid',
                    'name',
                ],
                'transcripts' => [
                    '*' => [
                        'entity',
                        'media' => [
                            'entity',
                        ],
                    ],
                ],
            ],
        ]);
});

it('allows for a member to add a new session', function () {
    // Setup
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder']);

    $mission = Mission::factory()->create([
        'status' => Approved::class,
    ]);

    $data = new MissionSessionFactory()->raw();

    // Act
    $response = actingAsTenantUser()->post(
        route('api.mission-sessions.store', [
            'include' => 'facilitator,speaker,classGroup,transcripts.media',
        ]),
        [
            'mission_ulid' => $mission->ulid,
            'facilitator_ulid' => Member::query()->where('id', $data['facilitator_id'])->first()->ulid,
            'speaker_ulid' => Member::query()->where('id', $data['speaker_id'])->first()?->ulid,
            'class_group_ulid' => ClassGroup::query()->where('id', $data['class_group_id'])->first()?->ulid,
            'starts_at' => now()->addDays(2)->toDateTimeString(),
            'ends_at' => now()->addDays(2)->addHours(2)->toDateTimeString(),
            'notes' => $data['notes'],
            'order' => $data['order'],
        ],
    );

    // Assert
    $response
        ->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'entity',
                'ulid',
                'starts_at',
                'ends_at',
                'notes',
                'facilitator' => [
                    'entity',
                    'ulid',
                    'first_name',
                    'last_name',
                ],
                'speaker' => [
                    'entity',
                    'ulid',
                    'first_name',
                    'last_name',
                ],
                'class_group' => [
                    'entity',
                    'ulid',
                    'name',
                ],
                'transcripts' => [
                    '*' => [
                        'entity',
                        'media' => [
                            'entity',
                        ],
                    ],
                ],
            ],
        ]);
});

it('allows a member to update a mission session', function () {
    // Setup
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder']);

    $mission = Mission::factory()->create([
        'status' => Approved::class,
    ]);

    $missionSession = MissionSession::factory()->create([
        'mission_id' => $mission->id,
    ]);

    $data = new MissionSessionFactory()->raw();

    // Act
    $response = actingAsTenantUser()->put(
        route('api.mission-sessions.update', [
            'ulid' => $missionSession->ulid,
            'include' => 'facilitator,speaker,classGroup,transcripts.media',
        ]),
        [
            'mission_ulid' => $mission->ulid,
            'facilitator_ulid' => Member::query()->where('id', $data['facilitator_id'])->first()->ulid,
            'speaker_ulid' => Member::query()->where('id', $data['speaker_id'])->first()?->ulid,
            'class_group_ulid' => ClassGroup::query()->where('id', $data['class_group_id'])->first()?->ulid,
            'starts_at' => now()->addDays(2)->toDateTimeString(),
            'ends_at' => now()->addDays(2)->addHours(2)->toDateTimeString(),
            'notes' => $data['notes'],
            'order' => $data['order'],
        ],
    );

    // Assert
    $response
        ->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'entity',
                'ulid',
                'starts_at',
                'ends_at',
                'notes',
                'facilitator' => [
                    'entity',
                    'ulid',
                    'first_name',
                    'last_name',
                ],
                'speaker' => [
                    'entity',
                    'ulid',
                    'first_name',
                    'last_name',
                ],
                'class_group' => [
                    'entity',
                    'ulid',
                    'name',
                ],
                'transcripts' => [
                    '*' => [
                        'entity',
                        'media' => [
                            'entity',
                        ],
                    ],
                ],
            ],
        ]);
});

it('enables the deletion of a mission session', function () {
    // Setup
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder']);

    $mission = Mission::factory()->create([
        'status' => Approved::class,
    ]);

    $missionSession = MissionSession::factory()->create([
        'mission_id' => $mission->id,
    ]);

    // Act
    $response = actingAsTenantUser()->delete(route('api.mission-sessions.destroy', [
        'ulid' => $missionSession->ulid,
    ]));

    // Assert
    $response->assertStatus(204);

    expect(MissionSession::find($missionSession->id))->toBeNull();
});

it('creates a session with only a class and times', function () {
    $client = actingAsTenantUser();
    $mission = Mission::factory()->create(['status' => Approved::class]);
    $classGroup = ClassGroup::factory()->create();

    $response = $client->postJson(route('api.mission-sessions.store', ['include' => 'classGroup']), [
        'mission_ulid' => $mission->ulid,
        'class_group_ulid' => $classGroup->ulid,
        'starts_at' => now()->addDays(2)->toDateTimeString(),
        'ends_at' => now()->addDays(2)->addHour()->toDateTimeString(),
    ]);

    $response
        ->assertSuccessful()
        ->assertJsonPath('data.class_group.ulid', $classGroup->ulid)
        ->assertJsonPath('data.notes', null)
        ->assertJsonPath('data.source', PRFSessionSource::PERSON->value)
        ->assertJsonPath('data.edited_by_person_at', null);
});

it('links an outside speaker', function () {
    $client = actingAsTenantUser();
    $mission = Mission::factory()->create(['status' => Approved::class]);
    $speaker = Speaker::factory()->create();

    $response = $client->postJson(route('api.mission-sessions.store', ['include' => 'externalSpeaker']), [
        'mission_ulid' => $mission->ulid,
        'external_speaker_ulid' => $speaker->ulid,
        'starts_at' => now()->addDays(2)->toDateTimeString(),
        'ends_at' => now()->addDays(2)->addHour()->toDateTimeString(),
    ]);

    $response
        ->assertSuccessful()
        ->assertJsonPath('data.external_speaker.ulid', $speaker->ulid)
        ->assertJsonPath('data.external_speaker.name', $speaker->name);
});

it('refuses a member speaker and an outside speaker together', function () {
    $client = actingAsTenantUser();
    $mission = Mission::factory()->create(['status' => Approved::class]);

    $response = $client->postJson(route('api.mission-sessions.store'), [
        'mission_ulid' => $mission->ulid,
        'speaker_ulid' => Member::factory()->create()->ulid,
        'external_speaker_ulid' => Speaker::factory()->create()->ulid,
        'starts_at' => now()->addDays(2)->toDateTimeString(),
        'ends_at' => now()->addDays(2)->addHour()->toDateTimeString(),
    ]);

    $response->assertUnprocessable()->assertJsonValidationErrors(['external_speaker_ulid']);
});

it('marks an AI session as a person\'s once a person edits it', function () {
    $client = actingAsTenantUser();
    $mission = Mission::factory()->create(['status' => Approved::class]);
    $missionSession = MissionSession::factory()->create([
        'mission_id' => $mission->id,
        'source' => PRFSessionSource::AI,
    ]);

    $response = $client->putJson(route('api.mission-sessions.update', ['ulid' => $missionSession->ulid]), [
        'mission_ulid' => $mission->ulid,
        'starts_at' => now()->addDays(2)->toDateTimeString(),
        'ends_at' => now()->addDays(2)->addHour()->toDateTimeString(),
        'order' => 0,
    ]);

    $response->assertSuccessful()->assertJsonPath('data.source', PRFSessionSource::PERSON->value);

    expect($missionSession->fresh()->edited_by_person_at)->not->toBeNull();
});

it('filters class groups by institution type', function () {
    $client = actingAsTenantUser();
    $primary = ClassGroup::factory()->create(['institution_type' => PRFInstitutionType::PRIMARY_SCHOOL]);
    $college = ClassGroup::factory()->create(['institution_type' => PRFInstitutionType::COLLEGE]);

    $response = $client->getJson(route('api.class-groups.index', [
        'filter' => ['institution_type' => PRFInstitutionType::PRIMARY_SCHOOL->value],
    ]));

    $response->assertSuccessful();

    expect(collect($response->json('data'))->pluck('ulid'))->toContain($primary->ulid)->not->toContain($college->ulid);
});
