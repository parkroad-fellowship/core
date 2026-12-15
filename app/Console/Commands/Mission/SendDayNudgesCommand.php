<?php

namespace App\Console\Commands\Mission;

use App\Console\Concerns\RunsForEachTenant;
use App\Enums\PRFMissionStatus;
use App\Models\Mission;
use App\Models\MissionNudgePush;
use App\Notifications\Mission\MissionDayNudgeNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class SendDayNudgesCommand extends Command
{
    use RunsForEachTenant;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'prf:missions:send-day-nudges';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Push the morning reminder to everyone on a mission today';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $sent = 0;

        $this->forEachTenant(function () use (&$sent): void {
            $sent += $this->nudgeTenantMissions();
        });

        $this->info("Sent {$sent} mission day push(es).");

        return $this->tenantExitCode();
    }

    private function nudgeTenantMissions(): int
    {
        $today = Carbon::now('Africa/Nairobi')->toDateString();
        $sent = 0;

        $missions = Mission::query()
            ->whereIn('status', [PRFMissionStatus::APPROVED, PRFMissionStatus::FULLY_SUBSCRIBED])
            ->whereDate('start_date', '<=', $today)
            ->whereDate('end_date', '>=', $today)
            ->with(['school', 'missionType', 'approvedSubscriptions.member.user'])
            ->get();

        foreach ($missions as $mission) {
            // Plain dates, compared as dates so the app time zone cannot shift the count.
            $start = Carbon::parse($mission->start_date->toDateString());
            $day = (int) $start->diffInDays(Carbon::parse($today)) + 1;
            $days = (int) $start->diffInDays(Carbon::parse($mission->end_date->toDateString())) + 1;

            foreach ($mission->approvedSubscriptions as $subscription) {
                $member = $subscription->member;

                // A member without an account has no stored choice, so reminders are on.
                if ($member === null || $member->user?->mission_reminders === false) {
                    continue;
                }

                $alreadySent = MissionNudgePush::withTrashed()
                    ->where('mission_id', $mission->id)
                    ->where('member_id', $member->id)
                    ->whereDate('sent_on', $today)
                    ->exists();

                if ($alreadySent) {
                    continue;
                }

                $member->notify(new MissionDayNudgeNotification($mission, $day, $days));

                MissionNudgePush::create([
                    'mission_id' => $mission->id,
                    'member_id' => $member->id,
                    'sent_on' => $today,
                    'sent_at' => Carbon::now(),
                ]);

                $sent++;
            }
        }

        return $sent;
    }
}
