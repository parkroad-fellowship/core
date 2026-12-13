<?php

use App\Enums\PRFMissionSubscriptionStatus;
use App\Enums\PRFNotificationType;
use App\Events\MissionSession\SessionsFilledByAI;
use App\Events\MissionSubscription\HeldApplicationCleared;
use App\Events\MissionSubscription\MissionSubscriptionExempted;
use App\Jobs\MissionSession\CreateJob;
use App\Models\AppSetting;
use App\Models\Course;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionSubscription;
use App\Notifications\MissionSession\MissionSessionAddedNotification;
use App\Notifications\MissionSession\SessionsFilledByAINotification;
use App\Notifications\MissionSubscription\CourseworkMissingNotification;
use App\Notifications\MissionSubscription\HeldApplicationClearedNotification;
use App\Notifications\MissionSubscription\SubscriptionExemptedNotification;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    // Seeds the roles that onboarding the factory member assigns.
    actingAsTenantUser();
    Notification::fake();
});

function subscribed(Mission $mission, PRFMissionSubscriptionStatus $status): MissionSubscription
{
    return MissionSubscription::factory()->create(['mission_id' => $mission->id, 'status' => $status]);
}

function missionDeskMember(): Member
{
    $member = Member::factory()->create();
    AppSetting::set('desk_emails.missions', [$member->personal_email], 'desk_emails', 'array');

    return $member;
}

// The apps route on these strings, so they are spelled out here rather than read from the enum.
it('keeps the type strings the apps read', function (PRFNotificationType $type, string $value) {
    expect($type->value)->toBe($value);
})->with([
    [PRFNotificationType::SESSION_ADDED,            'session_added'],
    [PRFNotificationType::SESSIONS_FILLED_BY_AI,    'sessions_filled_by_ai'],
    [PRFNotificationType::COURSEWORK_MISSING,       'coursework_missing'],
    [PRFNotificationType::SUBSCRIPTION_EXEMPTED,    'subscription_exempted'],
    [PRFNotificationType::HELD_APPLICATION_CLEARED, 'held_application_cleared'],
    [PRFNotificationType::REQUISITION_PAID_OUT,     'requisition_paid_out'],
]);

it('tells the approved team about an added session', function () {
    $mission = Mission::factory()->create();
    $approved = subscribed($mission, PRFMissionSubscriptionStatus::APPROVED)->member;
    $pending = subscribed($mission, PRFMissionSubscriptionStatus::PENDING)->member;
    $adder = subscribed($mission, PRFMissionSubscriptionStatus::APPROVED)->member;
    $adder->forceFill(['user_id' => auth()->id()])->save();

    $session = CreateJob::dispatchSync([
        'mission_ulid' => $mission->ulid,
        'starts_at' => now()->addWeek(),
        'ends_at' => now()->addWeek()->addHour(),
    ]);

    Notification::assertSentTo(
        $approved,
        MissionSessionAddedNotification::class,
        fn(MissionSessionAddedNotification $notification) => $notification->target() === [
            'kind' => 'mission_session',
            'ulids' => ['mission_session' => $session->ulid, 'mission' => $mission->ulid],
        ],
    );
    Notification::assertNotSentTo([$pending, $adder], MissionSessionAddedNotification::class);
});

it('tells the team and the mission desk about filled sessions', function () {
    $mission = Mission::factory()->create();
    $approved = subscribed($mission, PRFMissionSubscriptionStatus::APPROVED)->member;
    $desk = missionDeskMember();

    SessionsFilledByAI::dispatch($mission, 2);

    foreach ([$approved, $desk] as $recipient) {
        Notification::assertSentTo(
            $recipient,
            SessionsFilledByAINotification::class,
            fn(SessionsFilledByAINotification $notification) => $notification->target() === [
                'kind' => 'mission',
                'ulids' => ['mission' => $mission->ulid],
            ],
        );
    }
});

it('tells a member on applying what coursework is missing', function () {
    $mission = Mission::factory()->create();
    $course = Course::factory()->create();
    $mission->courses()->attach($course);

    $subscription = subscribed($mission, PRFMissionSubscriptionStatus::PENDING);

    Notification::assertSentTo(
        $subscription->member,
        CourseworkMissingNotification::class,
        fn(CourseworkMissingNotification $notification) => (
            $notification->courses === [$course->name]
            && $notification->target()['ulids']['mission_subscription'] === $subscription->ulid
        ),
    );
});

it('says nothing about coursework when none is missing', function () {
    $subscription = subscribed(Mission::factory()->create(), PRFMissionSubscriptionStatus::PENDING);

    Notification::assertNotSentTo($subscription->member, CourseworkMissingNotification::class);
});

it('tells an exempted member', function () {
    $subscription = subscribed(Mission::factory()->create(), PRFMissionSubscriptionStatus::PENDING);

    MissionSubscriptionExempted::dispatch($subscription);

    Notification::assertSentTo(
        $subscription->member,
        SubscriptionExemptedNotification::class,
        fn(SubscriptionExemptedNotification $notification) => (
            $notification->target()['ulids']['mission_subscription'] === $subscription->ulid
        ),
    );
});

it('tells the mission desk a held application is clear', function () {
    $desk = missionDeskMember();
    $subscription = subscribed(Mission::factory()->create(), PRFMissionSubscriptionStatus::PENDING);

    HeldApplicationCleared::dispatch($subscription);

    Notification::assertSentTo(
        $desk,
        HeldApplicationClearedNotification::class,
        fn(HeldApplicationClearedNotification $notification) => (
            $notification->target()['ulids']['mission_subscription'] === $subscription->ulid
        ),
    );
    Notification::assertNotSentTo($subscription->member, HeldApplicationClearedNotification::class);
});
