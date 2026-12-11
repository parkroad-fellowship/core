<?php

namespace App\Observers;

use App\Enums\PRFTranscriptionStatus;
use App\Events\Transcript\TranscriptSucceeded;
use App\Models\Transcript;

class TranscriptObserver
{
    public function updated(Transcript $transcript): void
    {
        if ($transcript->wasChanged('status') && $transcript->status === PRFTranscriptionStatus::SUCCEEDED) {
            TranscriptSucceeded::dispatch($transcript);
        }
    }
}
