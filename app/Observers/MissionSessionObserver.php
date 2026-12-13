<?php

namespace App\Observers;

use App\Enums\PRFMorphType;
use App\Jobs\Transcript\UnlinkJob;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Models\Transcript;

/**
 * Removing a session keeps its recordings: they go back to the mission, however it is removed.
 */
class MissionSessionObserver
{
    public function deleting(MissionSession $session): void
    {
        $this->returnRecordings($session);
    }

    /**
     * Fires before `deleting`, so the files are moved before a force delete removes the session's.
     */
    public function forceDeleting(MissionSession $session): void
    {
        $this->returnRecordings($session);
    }

    private function returnRecordings(MissionSession $session): void
    {
        Transcript::withTrashed()
            ->where(fn($query) => $query
                ->where('mission_session_id', $session->id)
                ->orWhere(fn($query) => $query->where('transcriptable_type', PRFMorphType::MISSION_SESSION)->where(
                    'transcriptable_id',
                    $session->id,
                )))
            ->get()
            ->each(function (Transcript $recording) use ($session): void {
                // Older rows name the session only as their owner.
                $recording->mission_session_id = $session->id;

                // Unlinking marks it as placed by a person, so the session filler leaves it alone.
                UnlinkJob::dispatchSync($recording);

                $this->moveFiles($session, $recording);
            });
    }

    /**
     * A recording uploaded straight onto the session has its files there, and they would go with
     * it. Stored paths depend only on the media id, so re-owning a file does not move it.
     */
    private function moveFiles(MissionSession $session, Transcript $recording): void
    {
        foreach ([
            Mission::MISSION_RECORDINGS => $recording->media,
            Transcript::TRANSCRIPT_TEXT => $recording->textFile,
        ] as $collection => $file) {
            if (
                $file?->getAttribute('model_type') !== $session->getMorphClass()
                || (int) $file->getAttribute('model_id') !== $session->id
            ) {
                continue;
            }

            $file->forceFill([
                'model_type' => new Mission()->getMorphClass(),
                'model_id' => $session->mission_id,
                'collection_name' => $collection,
            ])->save();
        }
    }
}
