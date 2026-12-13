<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Concerns\HandlesMedia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Speaker\AttachPhotoRequest;
use App\Http\Requests\Speaker\CreateRequest;
use App\Http\Requests\Speaker\UpdateRequest;
use App\Http\Resources\Speaker\Resource;
use App\Jobs\Speaker\CreateJob;
use App\Jobs\Speaker\DeletePhotoJob;
use App\Jobs\Speaker\EnsureMainPhotoJob;
use App\Jobs\Speaker\SetMainPhotoJob;
use App\Jobs\Speaker\UpdateJob;
use App\Models\Speaker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileUnacceptableForCollection;
use Spatie\QueryBuilder\QueryBuilder;

class SpeakerController extends Controller
{
    use HandlesMedia;

    protected ?string $modelClass = Speaker::class;

    protected ?string $resourceClass = Resource::class;

    /**
     * @return Builder<Speaker>
     */
    protected function baseQuery(): Builder
    {
        // The main photo is part of every speaker.
        return Speaker::query()->with('media');
    }

    public function store(CreateRequest $request): Resource
    {
        $item = CreateJob::dispatchSync($request->validated());

        return new Resource($this->findWithIncludes($item->ulid));
    }

    public function update(UpdateRequest $request, string $ulid): Resource
    {
        Speaker::query()->where('ulid', $ulid)->firstOrFail();

        UpdateJob::dispatchSync($request->validated(), $ulid);

        return new Resource($this->findWithIncludes($ulid));
    }

    public function attachPhoto(AttachPhotoRequest $request, string $ulid): Resource
    {
        $speaker = Speaker::query()->where('ulid', $ulid)->firstOrFail();

        try {
            $this->attachTemporaryMedia(
                $speaker,
                $request->safe()->string('media_file_storage_path')->toString(),
                Speaker::SPEAKER_PHOTOS,
            );
        } catch (FileUnacceptableForCollection) {
            throw ValidationException::withMessages([
                'media_file_storage_path' => 'The photo must be a JPEG or PNG image.',
            ]);
        }

        EnsureMainPhotoJob::dispatchSync($speaker);

        return new Resource($this->findWithIncludes($ulid));
    }

    public function setMainPhoto(string $ulid, string $media): Resource
    {
        $speaker = Speaker::query()->where('ulid', $ulid)->firstOrFail();

        $this->authorize('update', $speaker);

        $speaker->photos()->where('uuid', $media)->firstOrFail();

        SetMainPhotoJob::dispatchSync($speaker, $media);

        return new Resource($this->findWithIncludes($ulid));
    }

    public function deletePhoto(string $ulid, string $media): Response
    {
        $speaker = Speaker::query()->where('ulid', $ulid)->firstOrFail();

        $this->authorize('update', $speaker);

        DeletePhotoJob::dispatchSync($speaker, $media);

        return response()->noContent();
    }

    private function findWithIncludes(string $ulid): Speaker
    {
        /** @var Speaker */
        return QueryBuilder::for($this->baseQuery())
            ->allowedIncludes(...Speaker::INCLUDES)
            ->where('ulid', $ulid)
            ->firstOrFail();
    }
}
