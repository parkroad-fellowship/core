<?php

namespace App\Console\Concerns;

use App\Enums\PRFResponsibleDesk;
use App\Enums\PRFRole;
use App\Helpers\Utils;
use App\Models\Member;
use App\Models\MissionFollowUpSend;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

/**
 * A reminder about the missions desk's work as a whole: at most one of each kind a day, to the desk
 * addresses by email and to the missions secretaries in the app.
 */
trait RemindsMissionsDesk
{
    private function today(): Carbon
    {
        // A plain date, so the app time zone cannot shift it.
        return Carbon::parse(Carbon::now('Africa/Nairobi')->toDateString());
    }

    private function alreadyReminded(string $kind): bool
    {
        return MissionFollowUpSend::withTrashed()
            ->where('kind', $kind)
            ->whereDate('sent_on', $this->today()->toDateString())
            ->exists();
    }

    /**
     * Nothing is recorded when there is nobody to tell.
     */
    private function remindMissionsDesk(BaseNotification $notification, string $kind): int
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
            'kind' => $kind,
            'sent_on' => $this->today()->toDateString(),
            'sent_at' => Carbon::now(),
        ]);

        return 1;
    }
}
