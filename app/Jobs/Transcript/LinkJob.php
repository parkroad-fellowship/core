<?php

namespace App\Jobs\Transcript;

use App\Enums\PRFMorphType;
use App\Models\MissionSession;
use App\Models\Transcript;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A person moves a mission's recording onto one of that mission's sessions.
 */
class LinkJob
{
    use Dispatchable;

    public function __construct(
        public Transcript $transcript,
        public string $missionSessionULID,
    ) {}

    public function handle(): Transcript
    {
        // The session is locked so the AI session filler cannot remove it under the link, and the
        // transcript is re-read under a lock so a concurrent unlink cannot leave it with mixed owners.
        return DB::transaction(function (): Transcript {
            $session = MissionSession::query()
                ->where('ulid', $this->missionSessionULID)
                ->lockForUpdate()
                ->firstOrFail();

            $transcript = Transcript::query()->whereKey($this->transcript->id)->lockForUpdate()->firstOrFail();

            if ($session->mission_id !== $transcript->recordingMissionID()) {
                throw ValidationException::withMessages([
                    'mission_session_ulid' => 'The session is not part of the mission this was recorded on.',
                ]);
            }

            $transcript->update([
                'mission_session_id' => $session->id,
                'transcriptable_id' => $session->id,
                'transcriptable_type' => PRFMorphType::MISSION_SESSION,
                'linked_by_person_at' => now(),
            ]);

            return $transcript;
        });
    }
}
