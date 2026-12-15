<?php

namespace App\Jobs\MissionSession;

use App\Enums\PRFSessionSource;
use App\Jobs\Concerns\ResolvesULIDs;
use App\Models\ClassGroup;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\Speaker;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

class UpdateJob
{
    use Dispatchable;
    use ResolvesULIDs;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
        public string $ulid,
    ) {}

    public function handle(): MissionSession
    {
        $resolved = $this->resolveULIDs($this->data, [
            'mission_ulid' => Mission::class,
            'facilitator_ulid' => [Member::class, 'facilitator_id'],
            'speaker_ulid' => [Member::class, 'speaker_id'],
            'external_speaker_ulid' => [Speaker::class, 'external_speaker_id'],
            'class_group_ulid' => ClassGroup::class,
        ]);

        // A full update: optional relations and notes left out of the request are cleared.
        $attributes = [
            'mission_id' => $resolved['mission_id'],
            'facilitator_id' => $resolved['facilitator_id'] ?? null,
            'speaker_id' => $resolved['speaker_id'] ?? null,
            'external_speaker_id' => $resolved['external_speaker_id'] ?? null,
            'class_group_id' => $resolved['class_group_id'] ?? null,
            'starts_at' => $resolved['starts_at'],
            'ends_at' => $resolved['ends_at'],
            'notes' => $resolved['notes'] ?? null,
            'order' => $resolved['order'] ?? 0,
            // This job is only run for a person's edit, so the session is theirs from now on.
            'source' => PRFSessionSource::PERSON,
            'edited_by_person_at' => now(),
        ];

        // Locked, so this edit and a run of the AI session filler take turns.
        return DB::transaction(function () use ($attributes): MissionSession {
            $missionSession = MissionSession::query()->where('ulid', $this->ulid)->lockForUpdate()->firstOrFail();
            $missionSession->update($attributes);

            return $missionSession;
        });
    }
}
