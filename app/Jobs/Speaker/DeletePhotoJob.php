<?php

namespace App\Jobs\Speaker;

use App\Models\Speaker;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The row is deleted quietly so the files, which cannot be rolled back, are only removed once it is gone for good.
 */
class DeletePhotoJob
{
    use Dispatchable;

    public function __construct(
        public Speaker $speaker,
        public string $mediaUuid,
    ) {}

    public function handle(Filesystem $filesystem): void
    {
        // The speaker row is the lock every main-photo change takes, so a new main photo cannot be overwritten.
        $photo = DB::transaction(function (): Media {
            Speaker::query()->whereKey($this->speaker->id)->lockForUpdate()->firstOrFail();

            $photo = $this->speaker->photos()->where('uuid', $this->mediaUuid)->firstOrFail();
            $photo->deleteQuietly();

            EnsureMainPhotoJob::dispatchSync($this->speaker);

            return $photo;
        });

        $filesystem->removeAllFiles($photo);
    }
}
