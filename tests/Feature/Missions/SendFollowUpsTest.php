<?php

use App\Models\AppSetting;
use App\Models\DebriefNote;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionFollowUpSend;
use App\Notifications\Mission\MissionFollowUpNotification;
use App\States\Mission\Approved;
use App\States\Mission\Cancelled;
use App\States\Mission\FullySubscribed;
use App\States\Mission\Pending;
use App\States\Mission\Postponed;
use App\States\Mission\Serviced;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

// 2026-12-15 is a Tuesday, 2026-12-14 a Monday.

beforeEach(function () {
    Http::fake();
    Notification::fake();
    // Seeds the roles.
    actingAsTenantUser();
    AppSetting::set('desk_emails.missions', ['missions@example.org'], 'desk_emails', 'array');
    Carbon::setTestNow(Carbon::parse('2026-12-15 07:00', 'Africa/Nairobi'));
});

function missionsSecretary(): Member
{
    $member = Member::factory()->create();
    $member->user->assignRole('missions secretary');

    return $member;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function endedMission(string $endDate = '2026-12-14', array $attributes = []): Mission
{
    return Mission::factory()->create([
        'status' => Approved::class,
        'start_date' => $endDate,
        'end_date' => $endDate,
        ...$attributes,
    ]);
}

function sendFollowUps(): void
{
    test()->artisan('prf:missions:send-follow-ups')->assertSuccessful();
}

it('nudges the desk the day after a mission ends, once', function () {
    $secretary = missionsSecretary();
    $other = Member::factory()->create();
    $mission = endedMission();

    sendFollowUps();
    sendFollowUps();

    Notification::assertSentToTimes($secretary, MissionFollowUpNotification::class, 1);
    Notification::assertNotSentTo($other, MissionFollowUpNotification::class);
    Notification::assertSentOnDemandTimes(MissionFollowUpNotification::class, 1);
    Notification::assertSentOnDemand(
        MissionFollowUpNotification::class,
        fn($notification, array $channels, AnonymousNotifiable $notifiable) => (
            $notifiable->routes['mail'] === ['missions@example.org']
            && $channels === ['mail']
        ),
    );
    Notification::assertSentTo(
        $secretary,
        MissionFollowUpNotification::class,
        fn(MissionFollowUpNotification $notification, array $channels) => (
            !in_array('mail', $channels, true)
            && !$notification->digest
            && $notification->target() === ['kind' => 'mission', 'ulids' => ['mission' => $mission->ulid]]
            && str_contains($notification->lines[0], 'Debrief Notes')
        ),
    );
    expect(MissionFollowUpSend::query()->sole()->kind)->toBe(MissionFollowUpSend::DAY_AFTER);
});

it('lists a mission with nothing missing as ready to complete', function () {
    $secretary = missionsSecretary();
    DebriefNote::factory()->create(['mission_id' => endedMission()->id]);

    sendFollowUps();

    Notification::assertSentTo(
        $secretary,
        MissionFollowUpNotification::class,
        fn(MissionFollowUpNotification $notification) => str_ends_with($notification->lines[0], 'Ready to complete'),
    );
});

it('sends one digest on Monday, oldest first, targeting the oldest', function () {
    $secretary = missionsSecretary();
    Carbon::setTestNow(Carbon::parse('2026-12-14 07:00', 'Africa/Nairobi'));
    endedMission('2026-12-01');
    $oldest = endedMission('2026-11-01', ['status' => FullySubscribed::class]);

    sendFollowUps();
    sendFollowUps();

    Notification::assertSentToTimes($secretary, MissionFollowUpNotification::class, 1);
    Notification::assertSentTo(
        $secretary,
        MissionFollowUpNotification::class,
        fn(MissionFollowUpNotification $notification) => (
            $notification->digest
            && count($notification->lines) === 2
            && str_contains($notification->lines[0], '1 Nov 2026')
            && $notification->target()['ulids']['mission'] === $oldest->ulid
        ),
    );
});

it('sends nothing for missions that are completed, called off or still running', function (
    string $status,
    string $endDate,
) {
    missionsSecretary();
    Carbon::setTestNow(Carbon::parse('2026-12-14 07:00', 'Africa/Nairobi'));
    endedMission($endDate, ['status' => $status]);

    sendFollowUps();

    Notification::assertNothingSent();
    expect(MissionFollowUpSend::query()->count())->toBe(0);
})->with([
    [Serviced::class,  '2026-12-13'],
    [Cancelled::class, '2026-12-13'],
    [Postponed::class, '2026-12-13'],
    [Pending::class,   '2026-12-13'],
    [Approved::class,  '2026-12-14'],
]);

it('sends no digest on other days', function () {
    missionsSecretary();
    endedMission('2026-12-01');

    sendFollowUps();

    Notification::assertNothingSent();
});
