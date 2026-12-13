<?php

namespace App\Jobs\Transcript;

use App\Enums\PRFMorphType;
use App\Models\Transcript;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Validation\ValidationException;

/**
 * A person takes a recording off its session; it goes back to the mission.
 */
class UnlinkJob
{
    use Dispatchable;

    public function __construct(
        public Transcript $transcript,
    ) {}

    public function handle(): Transcript
    {
        $missionID = $this->transcript->recordingMissionID();

        if ($missionID === null) {
            throw ValidationException::withMessages([
                'transcript' => 'Only a mission recording can be unlinked.',
            ]);
        }

        $this->transcript->update([
            'mission_session_id' => null,
            'transcriptable_id' => $missionID,
            'transcriptable_type' => PRFMorphType::MISSION,
            'linked_by_person_at' => now(),
        ]);

        return $this->transcript;
    }
}
