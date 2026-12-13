<?php

use App\Enums\PRFMissionRole;
use App\Enums\PRFMissionSubscriptionStatus;
use App\Events\MissionSubscription\MissionSubscriptionStatusChanged;
use App\Models\MissionSubscription;
use App\Models\User;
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
