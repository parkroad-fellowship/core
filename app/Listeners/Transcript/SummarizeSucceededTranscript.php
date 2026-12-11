<?php

namespace App\Listeners\Transcript;

use App\Enums\PRFMorphType;
use App\Enums\PRFReportSummaryKind;
use App\Events\Transcript\TranscriptSucceeded;
use App\Jobs\ReportSummary\CreateJob;
use Illuminate\Contracts\Queue\ShouldQueue;

class SummarizeSucceededTranscript implements ShouldQueue
{
    public function handle(TranscriptSucceeded $event): void
    {
        // Nothing was said, so there is nothing to summarize.
        if (blank($event->transcript->transcription_content)) {
            return;
        }

        CreateJob::dispatchSync([
            'summarizable_type' => PRFMorphType::TRANSCRIPT->value,
            'summarizable_ulid' => $event->transcript->ulid,
            'kind' => PRFReportSummaryKind::TRANSCRIPT->value,
        ]);
    }
}
