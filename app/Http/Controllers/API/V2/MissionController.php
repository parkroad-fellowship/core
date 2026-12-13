<?php

namespace App\Http\Controllers\API\V2;

use App\Http\Controllers\Concerns\HandlesMedia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mission\V2\AttachMediaRequest;
use App\Jobs\Transcript\ProcessAudioTranscriptJob;
use App\Models\Mission;

class MissionController extends Controller
{
    use HandlesMedia;

    protected ?string $modelClass = Mission::class;

    public function attachMedia(AttachMediaRequest $request, string $ulid): \App\Http\Resources\Media\Resource
    {
        $mission = $this->findMediaOwner($ulid);

        $media = $this->attachTemporaryMedia(
            $mission,
            $request->safe()->string('media_file_storage_path')->toString(),
            $request->safe()->string('collection')->toString(),
        );

        if ($media->collection_name === Mission::MISSION_RECORDINGS && $mission instanceof Mission) {
            $this->transcribeOnce($media, function () use ($request, $media, $mission): void {
                ProcessAudioTranscriptJob::dispatch(
                    $media,
                    $mission,
                    $request->validated('recorded_at'),
                    $request->filled('duration_seconds') ? $request->integer('duration_seconds') : null,
                );
            });
        }

        return new \App\Http\Resources\Media\Resource($media);
    }
}
