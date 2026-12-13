<?php

use App\Enums\PRFMissionSubscriptionStatus;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionNudgePush;
use App\Models\MissionSubscription;
use App\Notifications\Mission\MissionDayNudgeNotification;
use App\States\Mission\Approved;
use App\States\Mission\Cancelled;
use App\States\Mission\FullySubscribed;
use App\States\Mission\Pending;
use App\States\Mission\Postponed;
use App\States\Mission\Serviced;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use NotificationChannels\Fcm\FcmChannel;

beforeEach(function () {
    Http::fake();
    Notification::fake();
    configureIntegration(['firebase.service_account_json' => '{"type":"service_account"}']);
    Carbon::setTestNow(Carbon::parse('2026-12-15 07:00', 'Africa/Nairobi'));
});

/**
 * @param  array<string, mixed>  $mission
 * @return array{0: Mission, 1: Member}
 */
function nudgeParticipant(
    array $mission = [],
    PRFMissionSubscriptionStatus $status = PRFMissionSubscriptionStatus::APPROVED,
): array {
    $mission = Mission::factory()->create([
        'status' => Approved::class,
        'start_date' => '2026-12-14',
        'end_date' => '2026-12-16',
        ...$mission,
    ]);
    $member = Member::factory()->create();
    $member->update(['fcm_tokens' => [['token' => 'device', 'app' => 'missions_app']]]);
    MissionSubscription::factory()->create([
        'mission_id' => $mission->id,
        'member_id' => $member->id,
        'status' => $status,
    ]);

    return [$mission, $member];
}

function sendDayNudges(): void
{
    test()->artisan('prf:missions:send-day-nudges')->assertSuccessful();
}

it('pushes each approved participant on each day of a running mission', function () {
    [, $member] = nudgeParticipant();

    sendDayNudges();

    Notification::assertSentTo(
        $member,
        MissionDayNudgeNotification::class,
        fn(MissionDayNudgeNotification $notification, array $channels) => (
            in_array(FcmChannel::class, $channels, true)
            && !in_array('mail', $channels, true)
            && $notification->day === 2
            && $notification->days === 3
        ),
    );
    expect(MissionNudgePush::query()->sole()->sent_on->toDateString())->toBe('2026-12-15');
});

it('does not push twice for the same day', function () {
    [, $member] = nudgeParticipant();

    sendDayNudges();
    sendDayNudges();

    Notification::assertSentToTimes($member, MissionDayNudgeNotification::class, 1);
});

it('pushes a fully subscribed mission', function () {
    [, $member] = nudgeParticipant(['status' => FullySubscribed::class]);

    sendDayNudges();

    Notification::assertSentTo($member, MissionDayNudgeNotification::class);
});

it('skips subscriptions that are not approved', function (PRFMissionSubscriptionStatus $status) {
    [, $member] = nudgeParticipant(status: $status);

    sendDayNudges();

    Notification::assertNotSentTo($member, MissionDayNudgeNotification::class);
})->with([
    PRFMissionSubscriptionStatus::PENDING,
    PRFMissionSubscriptionStatus::WITHDRAWN,
    PRFMissionSubscriptionStatus::CONFLICT,
]);

it('skips missions that are not on', function (string $status) {
    [, $member] = nudgeParticipant(['status' => $status]);

    sendDayNudges();

    Notification::assertNotSentTo($member, MissionDayNudgeNotification::class);
})->with([Serviced::class, Cancelled::class, Postponed::class, Pending::class]);

it('skips days before start_date and after end_date', function (string $now) {
    [, $member] = nudgeParticipant();
    Carbon::setTestNow(Carbon::parse($now, 'Africa/Nairobi'));

    sendDayNudges();

    Notification::assertNotSentTo($member, MissionDayNudgeNotification::class);
})->with(['2026-12-13 07:00', '2026-12-17 07:00']);

it('skips a member whose user turned mission reminders off', function () {
    [, $member] = nudgeParticipant();
    $member->user->update(['mission_reminders' => false]);

    sendDayNudges();

    Notification::assertNotSentTo($member, MissionDayNudgeNotification::class);
});

it('pushes a member with no user account', function () {
    [, $member] = nudgeParticipant();
    $member->forceFill(['user_id' => null])->saveQuietly();

    sendDayNudges();

    Notification::assertSentTo($member, MissionDayNudgeNotification::class);
});

it('targets the mission', function () {
    [$mission, $member] = nudgeParticipant();

    $stored = new MissionDayNudgeNotification($mission, 2, 3)->toArray($member);

    expect($stored['type'])
        ->toBe('mission_day_nudge')
        ->and($stored['target'])
        ->toBe(['kind' => 'mission', 'ulids' => ['mission' => $mission->ulid]])
        ->and($stored['title'])
        ->toBe("{$mission->school->name}: day 2 of 3");
});
