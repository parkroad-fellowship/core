<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Transcript\LinkRequest;
use App\Http\Resources\Transcript\Resource;
use App\Jobs\Transcript\LinkJob;
use App\Jobs\Transcript\UnlinkJob;
use App\Models\Transcript;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\JsonResource;

class TranscriptController extends Controller
{
    protected ?string $modelClass = Transcript::class;

    protected ?string $resourceClass = Resource::class;

    protected function baseQuery(): Builder
    {
        // Every transcript says which mission and session it is on; a mission recording reads its owner.
        return Transcript::query()->with(['missionSession.mission', 'transcriptable']);
    }

    public function link(LinkRequest $request, string $ulid): JsonResource
    {
        LinkJob::dispatchSync(
            Transcript::query()->where('ulid', $ulid)->firstOrFail(),
            $request->safe()->string('mission_session_ulid')->toString(),
        );

        return $this->showResource($ulid);
    }

    public function unlink(string $ulid): JsonResource
    {
        $transcript = Transcript::query()->where('ulid', $ulid)->firstOrFail();

        $this->authorize('update', $transcript);

        UnlinkJob::dispatchSync($transcript);

        return $this->showResource($ulid);
    }
}
