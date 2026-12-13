<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;

class Media extends SpatieMedia
{
    /** Custom property holding the ULID of the user who uploaded the file. */
    public const UPLOADED_BY_PROPERTY = 'uploaded_by_user_ulid';

    /**
     * The media resource names the uploader: one query per list, not one per file.
     *
     * @var list<string>
     */
    protected $with = ['uploadedByUser'];

    /**
     * Capture the owning tenant at creation time so media paths can be
     * scoped to a tenant without relying on runtime tenant context.
     */
    protected static function booted(): void
    {
        static::creating(function (Media $media): void {
            $media->tenant_id ??= $media->model?->tenant_id;
        });
    }

    /**
     * Kept in a custom property, not a column, hence the accessor as the foreign key. Only the
     * columns needed to name the person are read.
     *
     * @return BelongsTo<User, $this>
     */
    public function uploadedByUser(): BelongsTo
    {
        return $this
            ->belongsTo(User::class, 'uploader_ulid', 'ulid')
            ->select(['id', 'ulid', 'name', 'profile_photo_path'])
            ->withTrashed();
    }

    /**
     * @return Attribute<?string, never>
     */
    protected function uploaderUlid(): Attribute
    {
        return Attribute::get(fn(): ?string => $this->getCustomProperty(self::UPLOADED_BY_PROPERTY));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
