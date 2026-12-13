<?php

use App\Models\AppSetting;
use App\Models\Course;
use App\Models\Mission;
use App\Models\MissionType;
use App\Models\School;
use App\Models\SchoolTerm;

it('starts a new mission with the tenant\'s default courses', function () {
    $request = actingAsTenantUser();
    $default = Course::factory()->create();
    Course::factory()->create();
    AppSetting::set('missions.default_course_ulids', [$default->ulid], 'missions', 'array');

    $ulid = $request->postJson(route('api.missions.store'), [
        'school_term_ulid' => SchoolTerm::factory()->create()->ulid,
        'mission_type_ulid' => MissionType::factory()->create()->ulid,
        'school_ulid' => School::factory()->create()->ulid,
        'start_date' => now()->addWeek()->toDateString(),
        'end_date' => now()->addWeek()->toDateString(),
        'start_time' => '08:00',
        'end_time' => '17:00',
        'capacity' => 5,
    ])->assertSuccessful()->json('data.ulid');

    $mission = Mission::query()->where('ulid', $ulid)->firstOrFail();

    expect($mission->courses()->pluck('courses.ulid')->all())->toBe([$default->ulid]);
});

it('replaces a mission\'s courses', function () {
    $request = actingAsTenantUser(['missions secretary']);
    $mission = Mission::factory()->create();
    [$old, $new] = Course::factory()->count(2)->create()->all();
    $mission->courses()->attach($old);

    $request
        ->putJson(route('api.missions.update-courses', ['ulid' => $mission->ulid]), [
            'course_ulids' => [$new->ulid],
        ])
        ->assertOk()
        ->assertJsonCount(1, 'data.courses')
        ->assertJsonPath('data.courses.0.ulid', $new->ulid);

    expect($mission->courses()->pluck('courses.ulid')->all())->toBe([$new->ulid]);
    $this->assertDatabaseHas('course_mission', ['course_id' => $new->id, 'tenant_id' => tenancy()->tenant->id]);
});

it('refuses a course from another tenant', function () {
    $request = actingAsTenantUser(['missions secretary']);
    $mission = Mission::factory()->create();
    $own = tenancy()->tenant;
    initTenancy(createTenant());
    $foreign = Course::factory()->create();
    initTenancy($own);

    $request
        ->putJson(route('api.missions.update-courses', ['ulid' => $mission->ulid]), [
            'course_ulids' => [$foreign->ulid],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('course_ulids.0');

    expect($mission->courses()->count())->toBe(0);
});
