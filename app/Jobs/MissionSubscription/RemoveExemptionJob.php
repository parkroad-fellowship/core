<?php

namespace App\Jobs\MissionSubscription;

use App\Models\MissionSubscription;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Undoes an exemption. An application not yet approved is held again if coursework is missing;
 * an approval already given stands (exempting approves a pending one). To start over, the member
 * is withdrawn and applies again.
 */
class RemoveExemptionJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
    ) {}

    public function handle(): MissionSubscription
    {
        $missionSubscription = MissionSubscription::query()->where('ulid', $this->ulid)->firstOrFail();

        $missionSubscription->forceFill([
            'exempted_by' => null,
            'exempted_at' => null,
            'exemption_reason' => null,
        ])->save();

        return $missionSubscription;
    }
}
