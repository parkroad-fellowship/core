<?php

use App\Console\Commands\Finance\PruneImportsCommand;
use App\Console\Commands\Finance\SendMonthlyReportsCommand;
use App\Console\Commands\Mission\SendDayNudgesCommand;
use App\Console\Commands\Mission\SendFollowUpsCommand;
use App\Console\Commands\Mission\SendMorningDigestCommand;
use App\Console\Commands\Mission\SendScheduleReminderCommand;
use App\Console\Commands\Payment\PollPaymentStatusCommand;
use App\Console\Commands\Pledge\DispatchDueRemindersCommand;
use App\Console\Commands\Pledge\ReconcilePaymentsCommand;
use App\Console\Commands\Wrapped\ReleaseWrappedCommand;
use Illuminate\Support\Facades\Schedule;

// Every command below that touches tenant data runs once per tenant (RunsForEachTenant).

// Pledge reminders, once a day (the reminder ledger prevents duplicates).
Schedule::command(DispatchDueRemindersCommand::class)->daily()->withoutOverlapping()->onOneServer();

// Safety net for matching successful payments to pledges (normally done as each payment succeeds).
Schedule::command(ReconcilePaymentsCommand::class)->hourly()->withoutOverlapping()->onOneServer();

// The morning push on mission days (the push ledger prevents duplicates).
Schedule::command(SendDayNudgesCommand::class)
    ->dailyAt('07:00')
    ->timezone('Africa/Nairobi')
    ->withoutOverlapping()
    ->onOneServer();

// Missions desk follow-ups: the day after a mission ends, plus a Monday digest (ledger prevents duplicates).
Schedule::command(SendFollowUpsCommand::class)
    ->dailyAt('07:00')
    ->timezone('Africa/Nairobi')
    ->withoutOverlapping()
    ->onOneServer();

// What the missions desk still has to do, each morning (ledger prevents duplicates).
Schedule::command(SendMorningDigestCommand::class)
    ->dailyAt('07:00')
    ->timezone('Africa/Nairobi')
    ->withoutOverlapping()
    ->onOneServer();

// Asks the missions desk to share the schedule, Mondays and Thursdays (ledger prevents duplicates).
Schedule::command(SendScheduleReminderCommand::class)
    ->weeklyOn([1, 4], '08:00')
    ->timezone('Africa/Nairobi')
    ->withoutOverlapping()
    ->onOneServer();

// Weather forecasts for missions and events starting within the next 3 days, daily at 05:00.
Schedule::command(\App\Console\Commands\Mission\GenerateMissingWeatherRecommendationsCommand::class)
    ->dailyAt('05:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command(\App\Console\Commands\PRFEvent\GenerateMissingWeatherRecommendationsCommand::class)
    ->dailyAt('05:00')
    ->withoutOverlapping()
    ->onOneServer();

// AI report for every event that ended yesterday, daily at 06:00.
Schedule::command(\App\Console\Commands\PRFEvent\SummarizeEndedEventsCommand::class)
    ->dailyAt('06:00')
    ->withoutOverlapping()
    ->onOneServer();

// Webhooks are the primary signal; polling is a bounded fallback (see PollPaymentStatusCommand).
Schedule::command(PollPaymentStatusCommand::class)->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// Treasurer: last month's accountability workbook and impact summary, on the 1st at 06:00.
Schedule::command(SendMonthlyReportsCommand::class)->monthlyOn(1, '06:00')->withoutOverlapping()->onOneServer();

// Treasurer: fail unstarted and stuck workbook imports and delete their uploads. Hourly, so the
// 24 hour and 6 hour limits mean what they say.
Schedule::command(PruneImportsCommand::class)->hourly()->withoutOverlapping()->onOneServer();

// Idempotency keys are kept for 7 days.
Schedule::command(\App\Console\Commands\Idempotency\PruneKeysCommand::class)
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer();

// Missions Wrapped: every participating member's year, once a year (date in config/prf/wrapped.php).
Schedule::command(ReleaseWrappedCommand::class)
    ->yearlyOn(
        config()->integer('prf.wrapped.release.month'),
        config()->integer('prf.wrapped.release.day'),
        config()->string('prf.wrapped.release.time'),
    )
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('telescope:prune --hours=48')->daily()->environments(['production']);
Schedule::command('telescope:prune --hours=12')->daily()->environments(['staging', 'development']);

// Database backup twice a day, at 00:00 and 12:00.
Schedule::command('backup:run --only-db')->withoutOverlapping()->onOneServer()->twiceDailyAt(0, 12);

// Clean old backups twice a day, at 01:00 and 13:00.
Schedule::command('backup:clean')->withoutOverlapping()->onOneServer()->twiceDailyAt(1, 13);
