<?php

namespace App\Jobs\MissionSubscription;

use App\Enums\PRFMissionSubscriptionStatus;
use App\Events\MissionSubscription\MissionSubscriptionExempted;
use App\Models\MissionSubscription;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

class ExemptJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
        public int $userId,
        public ?string $reason = null,
    ) {}

    public function handle(): MissionSubscription
    {
        return DB::transaction(function (): MissionSubscription {
            // Locked, so two requests at once cannot both find it unexempted.
            $missionSubscription = MissionSubscription::query()
                ->where('ulid', $this->ulid)
                ->lockForUpdate()
                ->firstOrFail();

            // A second call changes nothing: who exempted and when stay as first recorded.
            if ($missionSubscription->exempted_at !== null) {
                return $missionSubscription;
            }

            $missionSubscription->forceFill([
                'exempted_by' => $this->userId,
                'exempted_at' => now(),
                'exemption_reason' => $this->reason,
            ])->save();

            MissionSubscriptionExempted::dispatch($missionSubscription);

            // Exempting also approves a pending application, the same way any approval is made.
            if ($missionSubscription->status === PRFMissionSubscriptionStatus::PENDING) {
                $approved = UpdateJob::dispatchSync(['status' => PRFMissionSubscriptionStatus::APPROVED], $this->ulid);
                assert($approved instanceof MissionSubscription);

                return $approved;
            }

            return $missionSubscription;
        });
    }
}
