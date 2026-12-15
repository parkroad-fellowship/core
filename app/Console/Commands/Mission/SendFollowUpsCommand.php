<?php

namespace App\Console\Commands\Mission;

use App\Console\Concerns\RunsForEachTenant;
use App\Enums\PRFMissionStatus;
use App\Enums\PRFResponsibleDesk;
use App\Enums\PRFRole;
use App\Helpers\Utils;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionFollowUpSend;
use App\Notifications\Mission\MissionFollowUpNotification;
use App\Services\MissionCompletionService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

class SendFollowUpsCommand extends Command
{
    use RunsForEachTenant;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'prf:missions:send-follow-ups';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remind the missions desk to follow up ended missions (digest on Mondays)';

    /**
     * Execute the console command.
     */
    public function handle(MissionCompletionService $completion): int
    {
        $sent = 0;

        $this->forEachTenant(function () use ($completion, &$sent): void {
            $sent += $this->sendDayAfterNudges($completion);
            $sent += $this->sendWeeklyDigest($completion);
        });

        $this->info("Sent {$sent} mission follow-up reminder(s).");

        return $this->tenantExitCode();
    }

    /**
     * One nudge per mission, the day after it ends.
     */
    private function sendDayAfterNudges(MissionCompletionService $completion): int
    {
        $yesterday = $this->today()->subDay()->toDateString();
        $sent = 0;

        foreach ($this->outstanding()->whereDate('end_date', $yesterday)->get() as $mission) {
            $alreadySent = MissionFollowUpSend::withTrashed()
                ->where('kind', MissionFollowUpSend::DAY_AFTER)
                ->where('mission_id', $mission->id)
                ->exists();

            if ($alreadySent) {
                continue;
            }

            $notification = new MissionFollowUpNotification($mission, [$this->summariseMission($mission, $completion)]);

            $sent += $this->sendToDesk($notification, MissionFollowUpSend::DAY_AFTER, $mission);
        }

        return $sent;
    }

    /**
     * On Mondays, every ended mission still not completed, oldest first.
     */
    private function sendWeeklyDigest(MissionCompletionService $completion): int
    {
        $today = $this->today();

        if (!$today->isMonday()) {
            return 0;
        }

        $alreadySent = MissionFollowUpSend::withTrashed()
            ->where('kind', MissionFollowUpSend::WEEKLY_DIGEST)
            ->whereDate('sent_on', $today->toDateString())
            ->exists();

        if ($alreadySent) {
            return 0;
        }

        $missions = $this
            ->outstanding()
            ->whereDate('end_date', '<', $today->toDateString())
            ->orderBy('end_date')
            ->orderBy('id')
            ->get();

        $oldest = $missions->first();

        if ($oldest === null) {
            return 0;
        }

        $lines = $missions
            ->map(fn(Mission $mission): string => $this->summariseMission($mission, $completion))
            ->values()
            ->all();

        return $this->sendToDesk(
            new MissionFollowUpNotification($oldest, $lines, digest: true),
            MissionFollowUpSend::WEEKLY_DIGEST,
            $oldest,
        );
    }

    /**
     * Emails the desk addresses and notifies the missions secretaries in the app, then records it.
     * Nothing is recorded when there is nobody to tell.
     */
    private function sendToDesk(MissionFollowUpNotification $notification, string $kind, Mission $mission): int
    {
        $emails = array_values(array_filter(Utils::getDeskEmails(PRFResponsibleDesk::MISSIONS_DESK)));
        $members = Member::query()->whereHas('user.roles', fn($query) => $query->where(
            'name',
            PRFRole::MISSIONS_SECRETARY->value,
        ))->get();

        if ($emails === [] && $members->isEmpty()) {
            return 0;
        }

        if ($emails !== []) {
            Notification::route('mail', $emails)->notify($notification);
        }

        Notification::send($members, $notification);

        MissionFollowUpSend::create([
            'mission_id' => $mission->id,
            'kind' => $kind,
            'sent_on' => $this->today()->toDateString(),
            'sent_at' => Carbon::now(),
        ]);

        return 1;
    }

    /**
     * Missions that can still be completed. Cancelled, postponed and never approved ones did not
     * happen, so there is nothing to follow up.
     *
     * @return Builder<Mission>
     */
    private function outstanding(): Builder
    {
        return Mission::query()
            ->whereIn('status', [PRFMissionStatus::APPROVED, PRFMissionStatus::FULLY_SUBSCRIBED])
            ->with(['school', 'missionType', 'accountingEvent', 'media']);
    }

    private function summariseMission(Mission $mission, MissionCompletionService $completion): string
    {
        $place = $mission->school?->name ?: $mission->missionType?->name;
        $missing = $completion->missingRequiredItems($mission);
        $state = $missing === [] ? 'Ready to complete' : implode('; ', $missing);

        return "{$place} (ended {$mission->end_date->format('j M Y')}): {$state}";
    }

    private function today(): Carbon
    {
        // A plain date, so the app time zone cannot shift it.
        return Carbon::parse(Carbon::now('Africa/Nairobi')->toDateString());
    }
}
