<?php

namespace App\Http\Controllers\API\V2;

use App\Http\Controllers\Concerns\HandlesMedia;
use App\Http\Controllers\Controller;
use App\Http\Requests\MissionSession\V2\AttachMediaRequest;
use App\Jobs\Transcript\ProcessAudioTranscriptJob;
use App\Models\MissionSession;
use Illuminate\Support\Facades\DB;

class MissionSessionController extends Controller
{
    use HandlesMedia;

    protected ?string $modelClass = MissionSession::class;

    public function attachMedia(AttachMediaRequest $request, string $ulid): \App\Http\Resources\Media\Resource
    {
        // Locked, so the AI session filler cannot remove the session while the audio lands on it.
        [$missionSession, $media] = DB::transaction(function () use ($request, $ulid): array {
            $missionSession = MissionSession::query()->where('ulid', $ulid)->lockForUpdate()->firstOrFail();

            return [
                $missionSession,
                $this->attachTemporaryMedia(
                    $missionSession,
                    $request->safe()->string('media_file_storage_path')->toString(),
                    $request->safe()->string('collection')->toString(),
                ),
            ];
        });

        $this->transcribeOnce($media, function () use ($media, $missionSession): void {
            ProcessAudioTranscriptJob::dispatch($media, $missionSession);
        });

        return new \App\Http\Resources\Media\Resource($media);
    }
}
