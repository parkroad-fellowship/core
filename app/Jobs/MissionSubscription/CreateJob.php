<?php

namespace App\Jobs\MissionSubscription;

use App\Enums\PRFMissionRole;
use App\Enums\PRFMissionSubscriptionStatus;
use App\Events\MissionSubscription\MissionSubscriptionCreated;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionSubscription;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Arr;

class CreateJob
{
    use Dispatchable;

    public function __construct(
        public array $data,
    ) {}

    public function handle(): MissionSubscription
    {
        $data = $this->data;

        $mission = Mission::query()->where('ulid', $data['mission_ulid'])->first();

        $member = Member::query()->where('ulid', $data['member_ulid'])->first();

        // If a mission subscription is soft deleted, restore it
        $missionSubscription = MissionSubscription::query()
            ->where('mission_id', $mission->id)
            ->where('member_id', $member->id)
            ->withTrashed()
            ->first();

        $notes = Arr::get($data, 'notes');

        if ($missionSubscription) {
            // A reused row is a new application: the notices and checks of a new one follow.
            $missionSubscription->statusReportedAsNew = true;
            $missionSubscription->restore();
            // The app goes on to use the ulid it sent, so the restored row takes it.
            $missionSubscription->update([
                'ulid' => Arr::get($data, 'ulid', $missionSubscription->ulid),
                'status' => PRFMissionSubscriptionStatus::PENDING,
                'mission_role' => PRFMissionRole::MEMBER,
                'notes' => $notes,
                'invited_to_group' => false,
                'invited_to_group_at' => null,
            ]);
            $missionSubscription->refresh();
            $missionSubscription->statusReportedAsNew = false;

            MissionSubscriptionCreated::dispatch($missionSubscription);

            return $missionSubscription;
        }

        // Otherwise, make a new entry
        return MissionSubscription::create([
            'ulid' => Arr::get($data, 'ulid'),
            'notes' => $notes,
            'status' => PRFMissionSubscriptionStatus::PENDING,
            'mission_id' => $mission->id,
            'member_id' => $member->id,
        ]);
    }
}
