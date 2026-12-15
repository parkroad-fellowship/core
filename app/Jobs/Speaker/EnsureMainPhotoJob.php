<?php

namespace App\Jobs\Speaker;

use App\Models\Speaker;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

/**
 * Marks the first photo as main when the speaker has photos and none is marked.
 */
class EnsureMainPhotoJob
{
    use Dispatchable;

    public function __construct(
        public Speaker $speaker,
    ) {}

    public function handle(): void
    {
        // Locked like SetMainPhotoJob, so the photos read here are not stale when one is marked.
        DB::transaction(function (): void {
            Speaker::query()->whereKey($this->speaker->id)->lockForUpdate()->firstOrFail();

            $photos = $this->speaker->photos()->get();

            if ($photos->contains(fn($photo) => $photo->getCustomProperty(Speaker::MAIN_PHOTO_PROPERTY) === true)) {
                return;
            }

            $photos->first()?->setCustomProperty(Speaker::MAIN_PHOTO_PROPERTY, true)->save();
        });
    }
}
