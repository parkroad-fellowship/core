<?php

namespace App\Listeners\MissionSession;

use App\Enums\PRFFeature;
use App\Events\DebriefNote\DebriefNoteSaved;
use App\Events\Transcript\TranscriptSucceeded;
use App\Jobs\MissionSession\FillFromNotesJob;
use App\Models\AppSetting;
use App\Models\Mission;

/**
 * New material about a mission queues one run of the session filler, two minutes out so that a
 * burst of notes is read together.
 */
class QueueSessionFill
{
    private const DELAY_SECONDS = 120;

    public function handle(DebriefNoteSaved|TranscriptSucceeded $event): void
    {
        if (!AppSetting::isFeatureEnabled(PRFFeature::AI_SESSION_FILLER)) {
            return;
        }

        $missionID = $event instanceof DebriefNoteSaved
            ? $event->debriefNote->mission_id
            : $event->transcript->recordingMissionID();

        $mission = $missionID === null ? null : Mission::query()->find($missionID);

        if ($mission !== null) {
            FillFromNotesJob::dispatch($mission)->delay(self::DELAY_SECONDS);
        }
    }
}
