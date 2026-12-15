<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use Database\Factories\SpeakerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;
use Spatie\QueryBuilder\AllowedFilter;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

#[Fillable([
    'ulid',
    'name',
    'phone_number',
    'email',
    'title',
    'bio',
    'created_by_ai',
])]
class Speaker extends Model implements HasMedia, HasQueryBuilderCapabilities
{
    use BelongsToTenant;
    /** @use HasFactory<SpeakerFactory> */
    use HasFactory;

    use HasModelPermissions;
    use HasULID;
    use InteractsWithMedia;
    use SoftDeletes;

    public const SPEAKER_PHOTOS = 'photos';

    public const MEDIA_COLLECTIONS = [self::SPEAKER_PHOTOS];

    /** Conversion name of the small square version of a photo. */
    public const THUMB_CONVERSION = 'thumb';

    /** Custom property marking the photo shown for the speaker. */
    public const MAIN_PHOTO_PROPERTY = 'is_main';

    public const INCLUDES = [
        'eventSpeakers',
        'photos',
    ];

    public const SORTS = ['created_at', 'updated_at', 'name'];

    /**
     * @return HasMany<EventSpeaker, $this>
     */
    public function eventSpeakers(): HasMany
    {
        return $this->hasMany(EventSpeaker::class);
    }

    /**
     * @return MorphMany<SpatieMedia, $this>
     */
    public function photos(): MorphMany
    {
        return $this->media()->where('collection_name', self::SPEAKER_PHOTOS)->orderBy('order_column');
    }

    /**
     * The photo marked as main, or the first one when none is marked.
     */
    public function mainPhoto(): ?SpatieMedia
    {
        $photos = $this->getMedia(self::SPEAKER_PHOTOS);

        return (
            $photos->first(
                fn(SpatieMedia $photo) => $photo->getCustomProperty(self::MAIN_PHOTO_PROPERTY) === true,
            ) ?? $photos->first()
        );
    }

    public function registerMediaCollections(): void
    {
        // Only formats the GD driver can always convert.
        $this->addMediaCollection(self::SPEAKER_PHOTOS)->acceptsMimeTypes(['image/jpeg', 'image/png']);
    }

    public function registerMediaConversions(?SpatieMedia $media = null): void
    {
        $this->addMediaConversion(self::THUMB_CONVERSION)->performOnCollections(self::SPEAKER_PHOTOS)->fit(
            Fit::Crop,
            400,
            400,
        );
    }

    /**
     * @return array<int, AllowedFilter>
     */
    public static function filters(): array
    {
        return [
            AllowedFilter::callback('search', function ($query, $value): void {
                // The query builder splits on commas; put a searched comma back.
                $term = implode(',', (array) $value);

                $query->where(function ($query) use ($term): void {
                    $query
                        ->whereLike('name', "%{$term}%")
                        ->orWhereLike('phone_number', "%{$term}%")
                        ->orWhereLike('email', "%{$term}%");
                });
            }),
        ];
    }

    protected function casts(): array
    {
        return [
            'created_by_ai' => 'boolean',
        ];
    }
}
