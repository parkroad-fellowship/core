<?php

namespace App\Console\Commands\Mission;

use App\Console\Concerns\RemindsMissionsDesk;
use App\Console\Concerns\RunsForEachTenant;
use App\Enums\PRFApprovalStatus;
use App\Models\Mission;
use App\Models\MissionFollowUpSend;
use App\Models\Requisition;
use App\Notifications\Mission\MissionMorningDigestNotification;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * One message a morning with what the missions desk still has to do: requisitions first, then
 * missions short of missioners, each soonest first. Nothing to do, nothing sent.
 */
class SendMorningDigestCommand extends Command
{
    use RemindsMissionsDesk;
    use RunsForEachTenant;

    /** How far ahead a mission with no requisition is raised. */
    private const REQUISITION_DAYS = 14;

    /** How far ahead a requisition that has entries but was not sent is raised. */
    private const UNSENT_DAYS = 3;

    /** How far ahead a mission short of missioners is raised. */
    private const MISSIONER_DAYS = 28;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'prf:missions:send-morning-digest';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Tell the missions desk which requisitions and missioners are still needed (daily)';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $sent = 0;

        $this->forEachTenant(function () use (&$sent): void {
            $sent += $this->sendDigest();
        });

        $this->info("Sent {$sent} missions desk digest(s).");

        return $this->tenantExitCode();
    }

    private function sendDigest(): int
    {
        if ($this->alreadyReminded(MissionFollowUpSend::MORNING_DIGEST)) {
            return 0;
        }

        $lines = [];
        $missionUlids = [];
        $urgent = false;

        foreach ($this->missionsStartingWithin(self::REQUISITION_DAYS) as $mission) {
            $days = (int) $this->today()->diffInDays(Carbon::parse($mission->start_date->toDateString()));
            $task = $this->requisitionTask($mission, $days);

            if ($task === null) {
                continue;
            }

            // The day before, or the day itself, is the last chance.
            $prefix = match ($days) {
                0 => 'TODAY: ',
                1 => 'TOMORROW: ',
                default => '',
            };

            $urgent = $urgent || $prefix !== '';
            $lines[] = $prefix . $this->place($mission) . ": {$task}";
            $missionUlids[] = $mission->ulid;
        }

        foreach ($this->missionsStartingWithin(self::MISSIONER_DAYS) as $mission) {
            // Zero when there is no capacity to fill.
            $needed = $mission->mission_subscriptions_needed;

            if ($needed <= 0) {
                continue;
            }

            $lines[] = $this->place($mission) . ": {$needed} more needed";
            $missionUlids[] = $mission->ulid;
        }

        if ($lines === []) {
            return 0;
        }

        return $this->remindMissionsDesk(
            new MissionMorningDigestNotification($lines, $urgent, count($lines) === 1 ? $missionUlids[0] : null),
            MissionFollowUpSend::MORNING_DIGEST,
        );
    }

    /**
     * What is left to do on a mission's requisition, or null. A rejected or recalled one can no
     * longer be sent from the app, so it counts as none. One sent or approved is left alone.
     */
    private function requisitionTask(Mission $mission, int $days): ?string
    {
        $live = $mission->requisitions->filter(fn(Requisition $requisition): bool => match (
            $requisition->approval_status
        ) {
            PRFApprovalStatus::PENDING => $requisition->requisitionItems->isNotEmpty(),
            PRFApprovalStatus::UNDER_REVIEW, PRFApprovalStatus::APPROVED, PRFApprovalStatus::GHOST => true,
            default => false,
        });

        if ($live->isEmpty()) {
            return 'fill in the requisition entries now';
        }

        $unsent = $live->where('approval_status', PRFApprovalStatus::PENDING);

        if ($days > self::UNSENT_DAYS || $unsent->isEmpty()) {
            return null;
        }

        return $unsent->contains(fn(Requisition $requisition): bool => $requisition->paymentInstruction === null)
            ? 'say who gets the money and ask for approval'
            : 'ask for approval of the requisition';
    }

    /**
     * Today's missions included, soonest first.
     *
     * @return Collection<int, Mission>
     */
    private function missionsStartingWithin(int $days): Collection
    {
        return Mission::query()
            ->goingAhead()
            ->whereDate('start_date', '>=', $this->today()->toDateString())
            ->whereDate('start_date', '<=', $this->today()->addDays($days)->toDateString())
            ->with(['school', 'missionType', 'requisitions.requisitionItems', 'requisitions.paymentInstruction'])
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();
    }

    private function place(Mission $mission): string
    {
        $place = $mission->school?->name ?: $mission->missionType?->name;

        return "{$place}, {$mission->start_date->format('D j M')}";
    }
}
