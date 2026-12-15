<?php

use App\Models\AppSetting;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionFollowUpSend;
use App\Notifications\Mission\MissionScheduleReminderNotification;
use App\States\Mission\Approved;
use App\States\Mission\Cancelled;
use App\States\Mission\FullySubscribed;
use App\States\Mission\Pending;
use App\States\Mission\Postponed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

// 2026-12-14 is a Monday.

beforeEach(function () {
    Http::fake();
    Notification::fake();
    // Seeds the roles.
    actingAsTenantUser();
    AppSetting::set('desk_emails.missions', ['missions@example.org'], 'desk_emails', 'array');
    Carbon::setTestNow(Carbon::parse('2026-12-14 08:00', 'Africa/Nairobi'));
});

function scheduleSecretary(): Member
{
    $member = Member::factory()->create();
    $member->user->assignRole('missions secretary');

    return $member;
}

function scheduledMission(string $status = Approved::class, string $date = '2026-12-20'): Mission
{
    return Mission::factory()->create(['status' => $status, 'start_date' => $date, 'end_date' => $date]);
}

function sendScheduleReminder(): void
{
    test()->artisan('prf:missions:send-schedule-reminder')->assertSuccessful();
}

it('asks the desk once a day, saying how many missions are on the schedule', function () {
    $secretary = scheduleSecretary();
    $other = Member::factory()->create();
    scheduledMission();
    scheduledMission(FullySubscribed::class);

    sendScheduleReminder();
    sendScheduleReminder();

    Notification::assertSentToTimes($secretary, MissionScheduleReminderNotification::class, 1);
    Notification::assertNotSentTo($other, MissionScheduleReminderNotification::class);
    Notification::assertSentOnDemandTimes(MissionScheduleReminderNotification::class, 1);
    Notification::assertSentOnDemand(
        MissionScheduleReminderNotification::class,
        fn($notification, array $channels, AnonymousNotifiable $notifiable) => (
            $notifiable->routes['mail'] === ['missions@example.org']
            && $channels === ['mail']
        ),
    );
    Notification::assertSentTo(
        $secretary,
        MissionScheduleReminderNotification::class,
        fn(MissionScheduleReminderNotification $notification, array $channels) => (
            !in_array('mail', $channels, true)
            && $notification->missionCount === 2
            && str_contains($notification->body($secretary), 'Share schedule')
            && $notification->target() === ['kind' => 'missions', 'ulids' => []]
        ),
    );
    expect(MissionFollowUpSend::query()->sole())
        ->kind->toBe(MissionFollowUpSend::SCHEDULE_REMINDER)
        ->mission_id->toBeNull();
});

it('sends nothing when the schedule would be empty', function (string $status, string $date) {
    scheduleSecretary();
    scheduledMission($status, $date);

    sendScheduleReminder();

    Notification::assertNothingSent();
    expect(MissionFollowUpSend::query()->count())->toBe(0);
})->with([
    [Pending::class,   '2026-12-20'],
    [Cancelled::class, '2026-12-20'],
    [Postponed::class, '2026-12-20'],
    [Approved::class,  '2026-12-10'],
]);

it('is scheduled for Mondays and Thursdays at 08:00 in Nairobi', function () {
    // Loads routes/console.php.
    test()->artisan('schedule:list')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())
        ->first(fn($event) => str_contains((string) $event->command, 'prf:missions:send-schedule-reminder'));

    expect($event->expression)
        ->toBe('0 8 * * 1,4')
        ->and((string) $event->timezone)
        ->toBe('Africa/Nairobi');
});
