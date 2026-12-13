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
        // Held until the session is gone (see MissionSession::delete()), so nothing new lands on it.
        MissionSession::withTrashed()->whereKey($session->id)->lockForUpdate()->value('id');

        $recordings = Transcript::withTrashed()->where(fn($query) => $query
            ->where('mission_session_id', $session->id)
            ->orWhere(fn($query) => $query->where('transcriptable_type', PRFMorphType::MISSION_SESSION)->where(
                'transcriptable_id',
                $session->id,
            )))->get();

        foreach ($recordings as $recording) {
            // Older rows name the session only as their owner.
            $recording->mission_session_id = $session->id;

            // Unlinking marks it as placed by a person, so the session filler leaves it alone.
            UnlinkJob::dispatchSync($recording, $session->id);
        }

        $this->moveFiles($session, $recordings->pluck('media_id')->all());
    }

    /**
     * Every file on the session goes to the mission, including originals and uploads still waiting
     * to be processed, or a force delete would destroy them. Only the audio a transcript plays
     * joins the mission's recordings; the rest keep their collection, so an original does not show
     * as a second recording. Stored paths depend only on the media id, so nothing moves on disk.
     *
     * @param  array<int, int>  $playedIDs
     */
    private function moveFiles(MissionSession $session, array $playedIDs): void
    {
        foreach ($session->media()->get() as $file) {
            $file->forceFill([
                'model_type' => new Mission()->getMorphClass(),
                'model_id' => $session->mission_id,
                'collection_name' => in_array($file->getKey(), $playedIDs)
                    ? Mission::MISSION_RECORDINGS
                    : $file->getAttribute('collection_name'),
            ])->save();
        }
    }
}
