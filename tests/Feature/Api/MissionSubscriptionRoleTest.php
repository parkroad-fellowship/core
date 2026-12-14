<?php

use App\Enums\PRFMissionRole;
use App\Enums\PRFMissionSubscriptionStatus;
use App\Events\MissionSubscription\MissionSubscriptionStatusChanged;
use App\Jobs\MissionSubscription\IdentifyConflictJob;
use App\Jobs\MissionSubscription\NotifyMemberJob;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;

function approvedSubscription(): MissionSubscription
{
    return MissionSubscription::factory()->create([
        'status' => PRFMissionSubscriptionStatus::APPROVED,
        'mission_role' => PRFMissionRole::MEMBER,
    ]);
}

it('changes a subscription role without its status', function () {
    $actor = actingAsStaticUser(User::factory()->create());
    $subscription = approvedSubscription();
    Event::fake([MissionSubscriptionStatusChanged::class]);

    $actor->putJson(route('api.mission-subscriptions.update', ['ulid' => $subscription->ulid]), [
        'mission_role' => PRFMissionRole::LEADER->value,
    ])->assertOk();

    expect($subscription->refresh())
        ->mission_role->toBe(PRFMissionRole::LEADER)
        ->status->toBe(PRFMissionSubscriptionStatus::APPROVED);
    Event::assertNotDispatched(MissionSubscriptionStatusChanged::class);
});

it('keeps the role when a null one is sent with a status', function () {
    $actor = actingAsStaticUser(User::factory()->create());
    $subscription = approvedSubscription();

    $actor->putJson(route('api.mission-subscriptions.update', ['ulid' => $subscription->ulid]), [
        'status' => PRFMissionSubscriptionStatus::WITHDRAWN->value,
        'mission_role' => null,
    ])->assertOk();

    expect($subscription->refresh())
        ->mission_role->toBe(PRFMissionRole::MEMBER)
        ->status->toBe(PRFMissionSubscriptionStatus::WITHDRAWN);
});

it('refuses a null status and an unknown role', function () {
    $actor = actingAsStaticUser(User::factory()->create());
    $subscription = approvedSubscription();

    $actor
        ->putJson(route('api.mission-subscriptions.update', ['ulid' => $subscription->ulid]), [
            'status' => null,
            'mission_role' => 99,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status', 'mission_role']);
});

it('does not let an ordinary member set a mission role', function () {
    $actor = actingAsStaticUser(User::factory()->create(), ['member']);
    $subscription = approvedSubscription();

    $actor->putJson(route('api.mission-subscriptions.update', ['ulid' => $subscription->ulid]), [
        'mission_role' => PRFMissionRole::LEADER->value,
    ])->assertForbidden();

    expect($subscription->refresh()->mission_role)->toBe(PRFMissionRole::MEMBER);
});

function ownApplication(User $user, PRFMissionSubscriptionStatus $status): MissionSubscription
{
    return MissionSubscription::factory()->create([
        'member_id' => Member::factory()->create(['user_id' => $user->id])->id,
        'status' => $status,
        'mission_role' => PRFMissionRole::MEMBER,
    ]);
}

it('lets an ordinary member withdraw their own application', function () {
    $user = User::factory()->create();
    $actor = actingAsStaticUser($user, ['member']);
    $subscription = ownApplication($user, PRFMissionSubscriptionStatus::APPROVED);

    $actor->putJson(route('api.mission-subscriptions.update', ['ulid' => $subscription->ulid]), [
        'status' => PRFMissionSubscriptionStatus::WITHDRAWN->value,
    ])->assertOk();

    expect($subscription->refresh()->status)->toBe(PRFMissionSubscriptionStatus::WITHDRAWN);
});

it('does not let an ordinary member approve their own application', function () {
    $user = User::factory()->create();
    $actor = actingAsStaticUser($user, ['member']);
    $subscription = ownApplication($user, PRFMissionSubscriptionStatus::PENDING);

    $actor->putJson(route('api.mission-subscriptions.update', ['ulid' => $subscription->ulid]), [
        'status' => PRFMissionSubscriptionStatus::APPROVED->value,
    ])->assertForbidden();

    expect($subscription->refresh()->status)->toBe(PRFMissionSubscriptionStatus::PENDING);
});

it('does not let an ordinary member withdraw someone else', function () {
    $actor = actingAsStaticUser(User::factory()->create(), ['member']);
    $subscription = approvedSubscription();

    $actor->putJson(route('api.mission-subscriptions.update', ['ulid' => $subscription->ulid]), [
        'status' => PRFMissionSubscriptionStatus::WITHDRAWN->value,
    ])->assertForbidden();

    expect($subscription->refresh()->status)->toBe(PRFMissionSubscriptionStatus::APPROVED);
});

it('checks for a clash before telling the member about a new application', function () {
    actingAsTenantUser();
    $mission = Mission::factory()->create();
    $member = Member::factory()->create();
    Bus::fake();

    MissionSubscription::factory()->create([
        'mission_id' => $mission->id,
        'member_id' => $member->id,
        'status' => PRFMissionSubscriptionStatus::PENDING,
    ]);

    Bus::assertChained([IdentifyConflictJob::class, NotifyMemberJob::class]);
});

it('lets a member approve when the role sent is the one already held', function () {
    $actor = actingAsStaticUser(User::factory()->create(), ['member']);
    $subscription = MissionSubscription::factory()->create([
        'status' => PRFMissionSubscriptionStatus::PENDING,
        'mission_role' => PRFMissionRole::LEADER,
    ]);

    $actor->putJson(route('api.mission-subscriptions.update', ['ulid' => $subscription->ulid]), [
        'status' => PRFMissionSubscriptionStatus::APPROVED->value,
        'mission_role' => PRFMissionRole::LEADER->value,
    ])->assertOk();

    expect($subscription->refresh())
        ->mission_role->toBe(PRFMissionRole::LEADER)
        ->status->toBe(PRFMissionSubscriptionStatus::APPROVED);
});
