<?php

namespace App\Jobs\Transcript;

use App\Enums\PRFMorphType;
use App\Models\Transcript;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes a recording off its session; it goes back to the mission. A person's unlink always applies.
 * A session being removed passes its own id, so a recording moved elsewhere meanwhile stays there.
 */
class UnlinkJob
{
    use Dispatchable;

    public function __construct(
        public Transcript $transcript,
        public ?int $onlyFromSessionID = null,
    ) {}

    public function handle(): Transcript
    {
        // Re-read under a lock, as LinkJob does, so a concurrent link cannot leave it with mixed owners.
        return DB::transaction(function (): Transcript {
            $transcript = Transcript::withTrashed()->whereKey($this->transcript->id)->lockForUpdate()->firstOrFail();

            $isOn =
                $transcript->mission_session_id
                ?? (
                    $transcript->transcriptable_type === PRFMorphType::MISSION_SESSION
                        ? $transcript->transcriptable_id
                        : null
                );

            if ($this->onlyFromSessionID !== null && $isOn !== $this->onlyFromSessionID) {
                return $transcript;
            }

            // Older rows name the session only as their owner; removing a session passes it in.
            $transcript->mission_session_id ??= $this->transcript->mission_session_id;

            $missionID = $transcript->recordingMissionID();

            if ($missionID === null) {
                throw ValidationException::withMessages([
                    'transcript' => 'Only a mission recording can be unlinked.',
                ]);
            }

            $transcript->update([
                'mission_session_id' => null,
                'transcriptable_id' => $missionID,
                'transcriptable_type' => PRFMorphType::MISSION,
                'linked_by_person_at' => now(),
            ]);

            return $transcript;
        });
    }
}
