<?php

namespace App\Jobs\Speaker;

use App\Models\Speaker;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

class SetMainPhotoJob
{
    use Dispatchable;

    public function __construct(
        public Speaker $speaker,
        public string $mediaUuid,
    ) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            foreach ($this->speaker->photos()->get() as $photo) {
                $photo->setCustomProperty(Speaker::MAIN_PHOTO_PROPERTY, $photo->uuid === $this->mediaUuid)->save();
            }
        });
    }
}
