<?php

use App\Enums\PRFCompletionStatus;
use App\Enums\PRFMissionSubscriptionStatus;
use App\Events\MissionSubscription\HeldApplicationCleared;
use App\Events\MissionSubscription\MissionSubscriptionExempted;
use App\Exceptions\CourseworkMissing;
use App\Filament\Resources\Members\Pages\EditMember;
use App\Filament\Resources\Members\RelationManagers\MissionSubscriptionsRelationManager as MemberSubscriptionsRelationManager;
use App\Filament\Resources\Missions\Pages\EditMission;
use App\Filament\Resources\Missions\RelationManagers\MissionSubscriptionsRelationManager;
use App\Models\AppSetting;
use App\Models\Course;
use App\Models\CourseMember;
use App\Models\CourseMission;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionSubscription;
use App\Models\MissionType;
use App\Models\School;
use App\Models\SchoolTerm;
use App\Notifications\MissionSubscription\CourseworkMissingNotification;
use App\Notifications\MissionSubscription\MissionSubscriptionReceivedNotification;
use App\Notifications\MissionSubscription\MissionSubscriptionStatusChangedNotification;
use App\Notifications\MissionSubscription\SubscriptionExemptedNotification;
use App\Rules\MissionSubscription\CourseworkDone;
use App\States\Mission\Approved;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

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

it('keeps no mission when its default courses cannot be attached', function () {
    $request = actingAsTenantUser();
    $default = Course::factory()->create();
    AppSetting::set('missions.default_course_ulids', [$default->ulid], 'missions', 'array');
    CourseMission::creating(fn() => throw new RuntimeException('Attach failed'));

    $request->postJson(route('api.missions.store'), [
        'school_term_ulid' => SchoolTerm::factory()->create()->ulid,
        'mission_type_ulid' => MissionType::factory()->create()->ulid,
        'school_ulid' => School::factory()->create()->ulid,
        'start_date' => now()->addWeek()->toDateString(),
        'end_date' => now()->addWeek()->toDateString(),
        'start_time' => '08:00',
        'end_time' => '17:00',
        'capacity' => 5,
    ])->assertServerError();

    expect(Mission::query()->count())->toBe(0);
});

it('replaces a mission\'s courses', function (string $method) {
    $request = actingAsTenantUser(['missions secretary']);
    $mission = Mission::factory()->create();
    [$old, $new] = Course::factory()->count(2)->create()->all();
    $mission->courses()->attach($old);

    $request
        ->json($method, route('api.missions.update-courses', ['ulid' => $mission->ulid]), [
            'course_ulids' => [$new->ulid],
        ])
        ->assertOk()
        ->assertJsonCount(1, 'data.courses')
        ->assertJsonPath('data.courses.0.ulid', $new->ulid);

    expect($mission->courses()->pluck('courses.ulid')->all())->toBe([$new->ulid]);
    $this->assertDatabaseHas('course_mission', ['course_id' => $new->id, 'tenant_id' => tenancy()->tenant->id]);
})->with(['PUT', 'PATCH']);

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

/**
 * A pending application for an upcoming mission that recommends one course, the hold on.
 *
 * @return array{MissionSubscription, Course}
 */
function heldApplication(bool $switchOn = true): array
{
    AppSetting::set('feature.hold_applications_for_coursework', $switchOn ? '1' : '0', 'features', 'boolean');

    $mission = Mission::factory()->create();
    $course = Course::factory()->create();
    $mission->courses()->attach($course);

    $subscription = MissionSubscription::factory()->create([
        'mission_id' => $mission->id,
        'status' => PRFMissionSubscriptionStatus::PENDING,
    ]);

    return [$subscription, $course];
}

function approveSubscription(TestCase $request, MissionSubscription $subscription): TestResponse
{
    return $request->putJson(route('api.mission-subscriptions.update', ['ulid' => $subscription->ulid]), [
        'status' => PRFMissionSubscriptionStatus::APPROVED->value,
    ]);
}

it('lists the mission\'s courses the member has not completed', function () {
    Notification::fake();
    $request = actingAsTenantUser(['missions secretary']);
    [$subscription, $missing] = heldApplication();
    $done = Course::factory()->create();
    $subscription->mission->courses()->attach($done);
    CourseMember::factory()->create([
        'course_id' => $done->id,
        'member_id' => $subscription->member_id,
        'completion_status' => PRFCompletionStatus::COMPLETE,
    ]);

    $request
        ->getJson(route('api.mission-subscriptions.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data.0.missing_courses')
        ->assertJsonPath('data.0.missing_courses.0.ulid', $missing->ulid)
        ->assertJsonPath('data.0.missing_courses.0.name', $missing->name)
        ->assertJsonPath('data.0.is_held', true)
        ->assertJsonPath('data.0.is_exempt', false)
        ->assertJsonPath('data.0.exemption', null);
});

it('lets a member apply with courses missing', function () {
    Notification::fake();
    $request = actingAsTenantUser(['member']);
    AppSetting::set('feature.hold_applications_for_coursework', '1', 'features', 'boolean');
    $mission = Mission::factory()->create();
    $mission->courses()->attach(Course::factory()->create());

    $request->postJson(route('api.mission-subscriptions.store'), [
        'mission_ulid' => $mission->ulid,
        'member_ulid' => Member::factory()->create()->ulid,
    ])->assertSuccessful()->assertJsonCount(1, 'data.missing_courses')->assertJsonPath('data.is_held', true);
});

it('refuses approval while held and the switch is on', function () {
    Notification::fake();
    $request = actingAsTenantUser(['missions secretary']);
    [$subscription, $course] = heldApplication();

    approveSubscription($request, $subscription)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'coursework_missing')
        ->assertJsonPath('courses.0.ulid', $course->ulid);

    expect($subscription->fresh()->status)->toBe(PRFMissionSubscriptionStatus::PENDING);
});

it('refuses a held approval written straight to the model', function () {
    Notification::fake();
    // Seeds the roles that onboarding the factory member assigns.
    actingAsTenantUser();
    [$subscription] = heldApplication();

    expect(fn() => $subscription->update(['status' => PRFMissionSubscriptionStatus::APPROVED]))
        ->toThrow(CourseworkMissing::class);
});

it('approves as today when the switch is off', function () {
    Notification::fake();
    $request = actingAsTenantUser(['missions secretary']);
    [$subscription] = heldApplication(switchOn: false);

    approveSubscription($request, $subscription)->assertOk()->assertJsonPath('data.is_held', false);

    expect($subscription->fresh()->status)->toBe(PRFMissionSubscriptionStatus::APPROVED);
});

it('approves a pending application on exempting', function () {
    Notification::fake();
    Event::fake([MissionSubscriptionExempted::class]);
    $request = actingAsTenantUser(['missions secretary']);
    [$subscription] = heldApplication();
    $this->freezeSecond();

    $request
        ->postJson(route('api.mission-subscriptions.exempt', ['ulid' => $subscription->ulid]), [
            'reason' => 'Has taught this before',
        ])
        ->assertOk()
        ->assertJsonPath('data.is_exempt', true)
        ->assertJsonPath('data.is_held', false)
        ->assertJsonPath('data.exemption.reason', 'Has taught this before')
        ->assertJsonPath('data.exemption.by', auth()->user()->name)
        ->assertJsonPath('data.exemption.at', now()->toJSON());

    Event::assertDispatched(MissionSubscriptionExempted::class);

    expect($subscription->fresh()->status)->toBe(PRFMissionSubscriptionStatus::APPROVED);
});

it('tells the member of the approval once when exempting', function () {
    Notification::fake();
    $request = actingAsTenantUser(['missions secretary']);
    [$subscription] = heldApplication();
    $route = ['ulid' => $subscription->ulid];
    // Forget what applying already sent.
    Notification::fake();

    $request->postJson(route('api.mission-subscriptions.exempt', $route))->assertOk();
    $request->postJson(route('api.mission-subscriptions.exempt', $route))->assertOk();

    Notification::assertSentToTimes($subscription->member, MissionSubscriptionStatusChangedNotification::class, 1);
    Notification::assertSentToTimes($subscription->member, SubscriptionExemptedNotification::class, 1);
});

it('undoing an exemption holds an unapproved application again', function () {
    Notification::fake();
    $request = actingAsTenantUser(['missions secretary']);
    [$subscription] = heldApplication();
    $subscription->update(['status' => PRFMissionSubscriptionStatus::CONFLICT]);
    $route = ['ulid' => $subscription->ulid];

    $request->postJson(route('api.mission-subscriptions.exempt', $route))->assertOk();
    $request
        ->deleteJson(route('api.mission-subscriptions.remove-exemption', $route))
        ->assertOk()
        ->assertJsonPath('data.is_exempt', false)
        ->assertJsonPath('data.is_held', true);

    approveSubscription($request, $subscription)->assertUnprocessable();
});

it('starts again without the exemption after being withdrawn or removed', function (bool $softDeleted) {
    Notification::fake();
    $request = actingAsTenantUser(['missions secretary']);
    [$subscription] = heldApplication();
    $subscription->mission->update(['start_date' => now()->addWeek(), 'end_date' => now()->addWeek()]);
    $route = ['ulid' => $subscription->ulid];

    $request->postJson(route('api.mission-subscriptions.exempt', $route))->assertOk();

    if ($softDeleted) {
        $subscription->fresh()->delete();
    } else {
        $request->patchJson(route('api.mission-subscriptions.update', $route), [
            'status' => PRFMissionSubscriptionStatus::WITHDRAWN->value,
        ])->assertOk()->assertJsonPath('data.is_exempt', false);
    }

    $request->postJson(route('api.mission-subscriptions.store'), [
        'mission_ulid' => $subscription->mission->ulid,
        'member_ulid' => $subscription->member->ulid,
    ])->assertSuccessful()->assertJsonPath('data.is_exempt', false)->assertJsonPath('data.is_held', true);

    expect($subscription->fresh()->status)->toBe(PRFMissionSubscriptionStatus::PENDING);
    approveSubscription($request, $subscription)->assertUnprocessable();
})->with(['withdrawn' => false, 'soft deleted' => true]);

it('needs the permission to approve as well as to exempt', function () {
    Notification::fake();
    $request = actingAsTenantUser(['treasurer']);
    auth()->user()->givePermissionTo(MissionSubscription::permission('exempt'));
    [$subscription] = heldApplication();

    $request->postJson(route('api.mission-subscriptions.exempt', ['ulid' => $subscription->ulid]))->assertForbidden();

    expect($subscription->fresh()->exempted_at)->toBeNull();
});

it('treats a reused row as a new application', function (string $from) {
    Notification::fake();
    $request = actingAsTenantUser(['missions secretary']);
    [$subscription] = heldApplication();
    $subscription->mission->update(['start_date' => now()->addWeek(), 'end_date' => now()->addWeek()]);
    $subscription->update(['invited_to_group' => true, 'invited_to_group_at' => now()]);
    match ($from) {
        'withdrawn' => $subscription->update(['status' => PRFMissionSubscriptionStatus::WITHDRAWN]),
        'conflict' => $subscription->update(['status' => PRFMissionSubscriptionStatus::CONFLICT]),
        'removed' => $subscription->delete(),
    };
    Notification::fake();

    $request->postJson(route('api.mission-subscriptions.store'), [
        'mission_ulid' => $subscription->mission->ulid,
        'member_ulid' => $subscription->member->ulid,
    ])->assertSuccessful();

    $fresh = $subscription->fresh();
    expect($fresh->invited_to_group)->toBeFalsy()->and($fresh->invited_to_group_at)->toBeNull();
    Notification::assertSentToTimes($subscription->member, MissionSubscriptionStatusChangedNotification::class, 1);
    Notification::assertSentToTimes($subscription->member, CourseworkMissingNotification::class, 1);
    Notification::assertSentOnDemand(MissionSubscriptionReceivedNotification::class);
})->with(['withdrawn', 'conflict', 'removed']);

it('cannot dodge a conflict by applying again', function () {
    Notification::fake();
    $request = actingAsTenantUser(['missions secretary']);
    $overlapping = [
        'status' => Approved::class,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek(),
        'start_time' => '08:00',
        'end_time' => '17:00',
    ];
    $member = Member::factory()->create();
    [$booked, $mission] = Mission::factory()->count(2)->create($overlapping)->all();
    MissionSubscription::factory()->create([
        'mission_id' => $booked->id,
        'member_id' => $member->id,
        'status' => PRFMissionSubscriptionStatus::APPROVED,
    ]);
    $subscription = MissionSubscription::factory()->create([
        'mission_id' => $mission->id,
        'member_id' => $member->id,
        'status' => PRFMissionSubscriptionStatus::CONFLICT,
    ]);
    Notification::fake();

    $request->postJson(route('api.mission-subscriptions.store'), [
        'mission_ulid' => $mission->ulid,
        'member_ulid' => $member->ulid,
    ])->assertSuccessful();

    expect($subscription->fresh()->status)->toBe(PRFMissionSubscriptionStatus::CONFLICT);
    Notification::assertSentToTimes($member, MissionSubscriptionStatusChangedNotification::class, 1);
});

it('only the mission desk can exempt', function () {
    Notification::fake();
    $request = actingAsTenantUser(['member']);
    [$subscription] = heldApplication();
    $route = ['ulid' => $subscription->ulid];

    $request->postJson(route('api.mission-subscriptions.exempt', $route))->assertForbidden();
    $request->deleteJson(route('api.mission-subscriptions.remove-exemption', $route))->assertForbidden();

    expect($subscription->fresh()->exempted_at)->toBeNull();
});

it('raises HeldApplicationCleared when the last missing course is completed', function () {
    Notification::fake();
    // Seeds the roles that onboarding the factory member assigns.
    actingAsTenantUser();
    [$subscription, $first] = heldApplication();
    $second = Course::factory()->create();
    $subscription->mission->courses()->attach($second);
    [$firstProgress, $secondProgress] = collect([
        $first,
        $second,
    ])->map(fn(Course $course) => CourseMember::factory()->create([
        'course_id' => $course->id,
        'member_id' => $subscription->member_id,
    ]))->all();
    Event::fake([HeldApplicationCleared::class]);

    $firstProgress->update(['completion_status' => PRFCompletionStatus::COMPLETE]);
    Event::assertNotDispatched(HeldApplicationCleared::class);

    $secondProgress->update(['completion_status' => PRFCompletionStatus::COMPLETE]);
    Event::assertDispatched(HeldApplicationCleared::class, fn(
        HeldApplicationCleared $event,
    ) => $event->missionSubscription->is($subscription));
});

it('holds, and clears, every application that is not approved', function () {
    Notification::fake();
    $request = actingAsTenantUser(['missions secretary']);
    [$subscription, $course] = heldApplication();
    $subscription->update(['status' => PRFMissionSubscriptionStatus::CONFLICT]);

    $request->getJson(route('api.mission-subscriptions.index'))->assertOk()->assertJsonPath('data.0.is_held', true);

    $progress = CourseMember::factory()->create([
        'course_id' => $course->id,
        'member_id' => $subscription->member_id,
    ]);
    Event::fake([HeldApplicationCleared::class]);
    $progress->update(['completion_status' => PRFCompletionStatus::COMPLETE]);

    Event::assertDispatched(HeldApplicationCleared::class);
});

it('neither holds nor clears a withdrawn application', function () {
    Notification::fake();
    $request = actingAsTenantUser(['missions secretary']);
    [$subscription, $course] = heldApplication();
    $subscription->update(['status' => PRFMissionSubscriptionStatus::WITHDRAWN]);

    $request->getJson(route('api.mission-subscriptions.index'))->assertOk()->assertJsonPath('data.0.is_held', false);

    $progress = CourseMember::factory()->create([
        'course_id' => $course->id,
        'member_id' => $subscription->member_id,
    ]);
    Event::fake([HeldApplicationCleared::class]);
    $progress->update(['completion_status' => PRFCompletionStatus::COMPLETE]);

    Event::assertNotDispatched(HeldApplicationCleared::class);
});

it('does not pass an exemption to another member put on the application', function () {
    Notification::fake();
    // Seeds the roles that onboarding the factory member assigns.
    actingAsTenantUser();
    [$subscription] = heldApplication();
    $subscription->forceFill(['exempted_by' => auth()->id(), 'exempted_at' => now()])->save();
    $other = Member::factory()->create();

    $rule = Validator::make(['status' => PRFMissionSubscriptionStatus::APPROVED->value], [
        'status' => [new CourseworkDone($subscription->mission_id, $other->id, $subscription)],
    ]);

    expect($rule->fails())
        ->toBeTrue()
        ->and(fn() => $subscription->update([
            'member_id' => $other->id,
            'status' => PRFMissionSubscriptionStatus::APPROVED,
        ]))
        ->toThrow(CourseworkMissing::class);
});

it('reads coursework and exemptors once however many subscriptions are listed', function (
    string $route,
    ?string $include,
) {
    Notification::fake();
    $request = actingAsTenantUser(['missions secretary']);
    [$first] = heldApplication();
    [$second] = heldApplication();
    $exemptor = auth()->user();
    // Both rows are the signed-in member's, so the nested include has something to load.
    $own = Member::factory()->create();
    $own->forceFill(['user_id' => $exemptor->id])->save();
    foreach ([$first, $second] as $subscription) {
        $subscription->forceFill([
            'member_id' => $own->id,
            'exempted_by' => $exemptor->id,
            'exempted_at' => now(),
        ])->save();
    }
    $url = route($route, $include === null ? [] : ['include' => $include]);

    DB::enableQueryLog();
    $request->getJson($url)->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    // The exemptors, eager or lazy, whatever the driver quotes identifiers with.
    $exemptorReads = $queries->filter(
        fn(string $sql) => preg_match('/from users where users\.id (in|=)/', str_replace(['"', '`'], '', $sql)) === 1,
    );

    expect($queries->filter(fn(string $sql) => str_contains($sql, 'course_mission')))
        ->toHaveCount(1)
        ->and($queries->filter(fn(string $sql) => str_contains($sql, 'course_members')))
        ->toHaveCount(1)
        ->and($exemptorReads)
        ->toHaveCount(1);
})->with([
    'subscriptions' => ['api.mission-subscriptions.index', null],
    'subscriptions with their own nested' => [
        'api.mission-subscriptions.index',
        'mission.loggedInMemberMissionSubscription',
    ],
    'missions' => ['api.missions.index', 'missionSubscriptions'],
]);

it('does not report a held bulk approval as a success', function () {
    Notification::fake();
    Filament::setCurrentPanel('admin');
    actingAsTenantUser(['super admin']);
    [$subscription] = heldApplication();

    Livewire::test(MissionSubscriptionsRelationManager::class, [
        'ownerRecord' => $subscription->mission,
        'pageClass' => EditMission::class,
    ])
        ->selectTableRecords([$subscription->getKey()])
        ->callAction(TestAction::make('bulk_approve')->table()->bulk())
        ->assertNotified('0 volunteers approved, 1 held for coursework');

    expect($subscription->fresh()->status)->toBe(PRFMissionSubscriptionStatus::PENDING);
});

it('refuses a held approval on the member\'s edit form', function () {
    Notification::fake();
    Filament::setCurrentPanel('admin');
    actingAsTenantUser(['super admin']);
    [$subscription] = heldApplication();

    Livewire::test(MemberSubscriptionsRelationManager::class, [
        'ownerRecord' => $subscription->member,
        'pageClass' => EditMember::class,
    ])
        ->filterTable('status', [PRFMissionSubscriptionStatus::PENDING->value])
        ->callAction(TestAction::make('edit')->table($subscription), [
            'status' => PRFMissionSubscriptionStatus::APPROVED->value,
        ])
        ->assertHasFormErrors(['status']);

    expect($subscription->fresh()->status)->toBe(PRFMissionSubscriptionStatus::PENDING);
});

it('does not let the form approve a withdrawn application on its old exemption', function () {
    Notification::fake();
    actingAsTenantUser();
    [$subscription] = heldApplication();
    // Quietly: a row left withdrawn with its exemption from before the observer cleared it.
    $subscription->forceFill([
        'status' => PRFMissionSubscriptionStatus::WITHDRAWN,
        'exempted_by' => auth()->id(),
        'exempted_at' => now(),
    ])->saveQuietly();

    $rule = Validator::make(['status' => PRFMissionSubscriptionStatus::APPROVED->value], [
        'status' => [new CourseworkDone($subscription->mission_id, $subscription->member_id, $subscription)],
    ]);

    expect($rule->fails())->toBeTrue();
});
