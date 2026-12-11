<?php

namespace App\Jobs\Transcript\Concerns;

use App\Models\Transcript;
use Spatie\MediaLibrary\HasMedia;

trait StoresTranscriptText
{
    /**
     * Save the text as {ulid}.txt on the transcript's owner, replacing any earlier copy.
     *
     * @return int|null the media id, or null when the owner is gone
     */
    private function storeTextFile(Transcript $transcript, string $text): ?int
    {
        $owner = $transcript->transcriptable;

        if (!$owner instanceof HasMedia) {
            return null;
        }

        $fileName = "{$transcript->ulid}.txt";

        // A retried run must not leave a second copy behind.
        $owner
            ->media()
            ->where('collection_name', Transcript::TRANSCRIPT_TEXT)
            ->where('file_name', $fileName)
            ->get()
            ->each(fn($media) => $media->delete());

        return $owner
            ->addMediaFromString($text)
            ->usingFileName($fileName)
            ->toMediaCollection(Transcript::TRANSCRIPT_TEXT)
            ->id;
    }
}
