<?php

namespace App\Console\Commands\Mission;

use App\Console\Concerns\RemindsMissionsDesk;
use App\Console\Concerns\RunsForEachTenant;
use App\Models\Mission;
use App\Models\MissionFollowUpSend;
use App\Notifications\Mission\MissionScheduleReminderNotification;
use Illuminate\Console\Command;

class SendScheduleReminderCommand extends Command
{
    use RemindsMissionsDesk;
    use RunsForEachTenant;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'prf:missions:send-schedule-reminder';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remind the missions desk to share the mission schedule (Mondays and Thursdays)';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $sent = 0;

        $this->forEachTenant(function () use (&$sent): void {
            if ($this->alreadyReminded(MissionFollowUpSend::SCHEDULE_REMINDER)) {
                return;
            }

            $count = Mission::query()->onSchedule()->count();

            if ($count === 0) {
                return;
            }

            $sent += $this->remindMissionsDesk(
                new MissionScheduleReminderNotification($count),
                MissionFollowUpSend::SCHEDULE_REMINDER,
            );
        });

        $this->info("Sent {$sent} mission schedule reminder(s).");

        return $this->tenantExitCode();
    }
}
