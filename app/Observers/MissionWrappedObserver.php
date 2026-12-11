<?php

namespace App\Observers;

use App\Enums\PRFProcessingStatus;
use App\Events\MissionWrapped\MissionWrappedCompleted;
use App\Models\MissionWrapped;

class MissionWrappedObserver
{
    public function updated(MissionWrapped $wrapped): void
    {
        if ($wrapped->wasChanged('status') && $wrapped->status === PRFProcessingStatus::COMPLETED) {
            MissionWrappedCompleted::dispatch($wrapped);
        }
    }
}
