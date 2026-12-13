<?php

namespace App\Http\Controllers\Concerns;

use App\Jobs\Media\DeleteTemporaryFileJob;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Shared media endpoints for controllers whose `$modelClass` implements HasMedia
 * and declares a `MEDIA_COLLECTIONS` constant.
 *
 * Media is always resolved through its owner, so a request can never read or
 * delete media belonging to another record.
 */
trait HandlesMedia
{
    private const SOURCE_NAME = 'source_file_name';

    private const SOURCE_HASH = 'source_sha256';

    private const TRANSCRIPTION_DISPATCHED = 'transcription_dispatched';

    public function getMedia(Request $request, string $ulid): AnonymousResourceCollection
    {
        $owner = $this->findMediaOwner($ulid);

        $this->authorize('view', $owner);

        $collections = $this->requestedMediaCollections($request);

        return \App\Http\Resources\Media\Resource::collection(
            collect($collections)->flatMap(fn(string $collection) => $owner->getMedia($collection))->values(),
        );
    }

    /**
     * The uploader may remove their own media; anyone else needs update rights on the owner.
     */
    public function deleteMedia(string $ulid, string $mediaUuid): Response
    {
        $owner = $this->findMediaOwner($ulid);

        $media = $owner->media()->where('uuid', $mediaUuid)->firstOrFail();

        if (!$media instanceof Media) {
            throw new LogicException('Media relation returned an unexpected model.');
        }

        if ($media->getCustomProperty(\App\Models\Media::UPLOADED_BY_PROPERTY) !== Auth::user()?->ulid) {
            $this->authorize('update', $owner);
        }

        $media->delete();

        return response()->noContent();
    }

    protected function findMediaOwner(string $ulid): Model&HasMedia
    {
        $owner = $this->mediaOwnerClass()::query()->where('ulid', $ulid)->firstOrFail();

        if (!$owner instanceof HasMedia) {
            throw new LogicException($owner::class . ' does not implement ' . HasMedia::class . '.');
        }

        return $owner;
    }

    /**
     * @param  array<string, mixed>  $customProperties
     */
    protected function attachUploadedMedia(
        HasMedia $owner,
        UploadedFile $file,
        string $collection,
        array $customProperties = [],
    ): Media {
        return $owner
            ->addMedia($file)
            ->withCustomProperties($this->withUploader($customProperties))
            ->toMediaCollection($collection)
            ->load('uploadedByUser');
    }

    /**
     * Attach a file the client already uploaded to the temporary disk, then clean up the temporary copy.
     *
     * Safe to repeat: registering the same upload again returns the media already attached. Phones reuse
     * file names (a picked `recording.m4a`), so the name alone does not identify an upload: while the
     * temporary blob is still there its contents must match too.
     *
     * @param  array<string, mixed>  $customProperties
     */
    protected function attachTemporaryMedia(
        HasMedia $owner,
        string $storagePath,
        string $collection,
        array $customProperties = [],
    ): Media {
        $fileName = basename($storagePath);

        // A retry can arrive while a slow first attempt is still copying the file.
        $lock = Cache::lock(
            'attach-media:'
                . sha1(implode('|', [$owner::class, $owner->media()->getParentKey(), $collection, $fileName])),
            900,
        );

        // Same code as IdempotentRequests, so the app's queue retries instead of giving up.
        if (!$lock->get()) {
            abort(response()->json(
                [
                    'message' => 'This file is still being attached.',
                    'code' => 'idempotency_key_in_progress',
                ],
                409,
                ['Retry-After' => '1'],
            ));
        }

        $localCopy = tempnam(sys_get_temp_dir(), 'prf-media-');

        try {
            if ($localCopy === false) {
                throw new LogicException('Could not stage the temporary media file.');
            }

            $attached = $owner
                ->media()
                ->where('collection_name', $collection)
                ->where('custom_properties->' . self::SOURCE_NAME, $fileName)
                ->latest('id')
                ->get();

            $response = Http::sink($localCopy)->get(Storage::disk('azure_tmp')->url($storagePath));

            // The blob is deleted once attached, so a late retry finds only the media. Only a ULID name
            // (the app's kept files) is unique enough to trust without the contents: under a name like
            // `recording.m4a` this could be a second recording that never reached the temporary disk.
            $existing = $response->notFound() && Str::isUlid(pathinfo($fileName, PATHINFO_FILENAME))
                ? $attached->first()
                : null;

            if ($existing instanceof Media) {
                return $existing;
            }

            $response->throw();

            $hash = (string) hash_file('sha256', $localCopy);

            foreach ($attached as $media) {
                if (!$media instanceof Media || $media->getCustomProperty(self::SOURCE_HASH) !== $hash) {
                    continue;
                }

                // An attempt that died mid-copy leaves a row without a file.
                if (!Storage::disk($media->disk)->exists($media->getPathRelativeToRoot())) {
                    $media->delete();

                    continue;
                }

                DeleteTemporaryFileJob::dispatch(['azure_tmp', 'azure'], $storagePath);

                return $media;
            }

            $media = $owner
                ->addMedia($localCopy)
                ->usingFileName($fileName)
                ->withCustomProperties($this->withUploader([
                    ...$customProperties,
                    self::SOURCE_NAME => $fileName,
                    self::SOURCE_HASH => $hash,
                ]))
                ->toMediaCollection($collection);

            DeleteTemporaryFileJob::dispatch(['azure_tmp', 'azure'], $storagePath);

            return $media->load('uploadedByUser');
        } finally {
            if ($localCopy !== false && is_file($localCopy)) {
                unlink($localCopy);
            }

            $lock->release();
        }
    }

    /**
     * Start transcription for attached media unless an earlier attempt already did.
     *
     * @param  Closure(): mixed  $dispatch
     */
    protected function transcribeOnce(Media $media, Closure $dispatch): void
    {
        // Locked and re-read, so two requests cannot both find the marker missing.
        Cache::lock("transcribe-media:{$media->uuid}", 60)->block(10, function () use ($media, $dispatch): void {
            $media->refresh();

            if ($media->hasCustomProperty(self::TRANSCRIPTION_DISPATCHED)) {
                return;
            }

            // The closure must discard the PendingDispatch so the job is queued before the marker is saved.
            $dispatch();

            $media->setCustomProperty(self::TRANSCRIPTION_DISPATCHED, true)->save();
        });
    }

    protected function uploadedMediaFile(Request $request, string $key = 'media_file'): UploadedFile
    {
        $file = $request->file($key);

        if (!$file instanceof UploadedFile) {
            throw ValidationException::withMessages([$key => 'A single file upload is required.']);
        }

        return $file;
    }

    /**
     * @return class-string<Model>
     */
    protected function mediaOwnerClass(): string
    {
        $class = $this->modelClass;

        if ($class === null || !is_a($class, Model::class, true) || !is_a($class, HasMedia::class, true)) {
            throw new LogicException(static::class
            . ' must set $modelClass to an Eloquent model implementing HasMedia.');
        }

        return $class;
    }

    /**
     * @return list<string>
     */
    protected function mediaCollections(): array
    {
        $collections = constant($this->mediaOwnerClass() . '::MEDIA_COLLECTIONS');

        return is_array($collections) ? array_values(array_filter($collections, is_string(...))) : [];
    }

    /**
     * Accepts `?collection=a`, `?collections=a,b` or `?collections[]=a&collections[]=b`.
     *
     * @return list<string>
     */
    private function requestedMediaCollections(Request $request): array
    {
        $requested = $request->query('collections', $request->query('collection'));

        $collections = is_string($requested) ? explode(',', $requested) : Arr::wrap($requested);
        $collections = array_values(array_filter($collections, fn(mixed $value) => is_string($value) && $value !== ''));

        Validator::make(['collections' => $collections], [
            'collections' => ['required', 'array', 'min:1'],
            'collections.*' => ['string', Rule::in($this->mediaCollections())],
        ])->validate();

        return $collections;
    }

    /**
     * @param  array<string, mixed>  $customProperties
     * @return array<string, mixed>
     */
    private function withUploader(array $customProperties): array
    {
        return [...$customProperties, \App\Models\Media::UPLOADED_BY_PROPERTY => Auth::user()?->ulid];
    }
}
