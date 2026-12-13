<?php

namespace App\Jobs\Speaker;

use App\Models\Speaker;
use Illuminate\Foundation\Bus\Dispatchable;

class DeletePhotoJob
{
    use Dispatchable;

    public function __construct(
        public Speaker $speaker,
        public string $mediaUuid,
    ) {}

    public function handle(): void
    {
        $this->speaker->photos()->where('uuid', $this->mediaUuid)->firstOrFail()->delete();

        EnsureMainPhotoJob::dispatchSync($this->speaker);
    }
}
