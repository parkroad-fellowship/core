<?php

namespace App\Jobs\MissionSession;

use App\Enums\PRFSessionSource;
use App\Events\MissionSession\MissionSessionAdded;
use App\Jobs\Concerns\ResolvesULIDs;
use App\Models\ClassGroup;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\Speaker;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Arr;

class CreateJob
{
    use Dispatchable;
    use ResolvesULIDs;

    public function __construct(
        public array $data,
    ) {}

    public function handle(): MissionSession
    {
        $data = $this->resolveULIDs($this->data, [
            'mission_ulid' => Mission::class,
            'facilitator_ulid' => [Member::class, 'facilitator_id'],
            'speaker_ulid' => [Member::class, 'speaker_id'],
            'external_speaker_ulid' => [Speaker::class, 'external_speaker_id'],
            'class_group_ulid' => ClassGroup::class,
        ]);

        $missionSession = MissionSession::create([
            'ulid' => Arr::get($data, 'ulid'),
            'mission_id' => $data['mission_id'],
            'facilitator_id' => $data['facilitator_id'] ?? null,
            'speaker_id' => $data['speaker_id'] ?? null,
            'external_speaker_id' => $data['external_speaker_id'] ?? null,
            'class_group_id' => $data['class_group_id'] ?? null,
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
            'notes' => $data['notes'] ?? null,
            'source' => $data['source'] ?? PRFSessionSource::PERSON,
        ]);

        MissionSessionAdded::dispatch($missionSession, auth()->id());

        return $missionSession;
    }
}
