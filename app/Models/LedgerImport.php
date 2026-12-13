<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFProcessingStatus;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use App\Notifications\LedgerImport\LedgerImportCompletedNotification;
use Database\Factories\LedgerImportFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * An upload of the treasurer's cashbook workbook. The file is deleted once the import finishes.
 */
#[Fillable([
    'file_path',
    'original_name',
    'year',
    'status',
    'mapping',
    'void_unaccounted',
    'summary',
    'error',
    'imported_by',
    'completed_at',
])]
class LedgerImport extends Model implements HasQueryBuilderCapabilities
{
    use BelongsToTenant;
    /** @use HasFactory<LedgerImportFactory> */
    use HasFactory;
    use HasModelPermissions;
    use HasULID;
    use SoftDeletes;

    public const INCLUDES = [];

    public const SORTS = ['created_at', 'updated_at'];

    /**
     * The durable disk: the web and queue containers don't share a filesystem, and a redeploy empties it.
     */
    public static function diskName(): string
    {
        return config()->string('filesystems.default');
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    /**
     * The current tenant's folder for uploads; the durable disk is shared between tenants.
     */
    public static function directory(): string
    {
        return 'finance-imports/' . tenant()?->getTenantKey();
    }

    public function deleteUpload(): void
    {
        self::disk()->delete((string) $this->file_path);
    }

    /**
     * The worker's claim on a confirmed import. False when it was abandoned since it was read. The
     * new `updated_at` also stops a prune that read the row earlier.
     */
    public function claimForRun(): bool
    {
        return self::query()
            ->whereKey($this->getKey())
            ->where('status', PRFProcessingStatus::PROCESSING)
            ->whereNull('completed_at')
            ->update(['updated_at' => now()]) === 1;
    }

    /**
     * Fail the import, delete its upload and tell whoever uploaded it. Does nothing if the import
     * has moved on since this model was read: a new status, or a worker that has just started it.
     */
    public function abandon(string $reason): void
    {
        $claimed = self::query()
            ->whereKey($this->getKey())
            ->where('status', $this->status)
            ->where('updated_at', $this->getRawOriginal('updated_at'))
            ->update([
                'status' => PRFProcessingStatus::FAILED,
                'error' => Str::limit($reason, 1000),
                'completed_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        $this->refresh();
        $this->deleteUpload();
        $this->importedBy?->notify(new LedgerImportCompletedNotification($this));
    }

    protected function casts(): array
    {
        return [
            'status' => PRFProcessingStatus::class,
            'year' => 'integer',
            'mapping' => 'array',
            'void_unaccounted' => 'boolean',
            'summary' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return array<int, \Spatie\QueryBuilder\AllowedFilter>
     */
    public static function filters(): array
    {
        return [];
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }
}
