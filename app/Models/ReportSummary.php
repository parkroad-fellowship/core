<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFMorphType;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use Database\Factories\ReportSummaryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\QueryBuilder\AllowedFilter;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * One AI summary of a record. Regenerating creates another, which keeps the history.
 *
 * @property PRFMorphType $summarizable_type
 * @property int $summarizable_id
 * @property PRFReportSummaryKind $kind
 * @property PRFProcessingStatus $status
 */
#[Fillable([
    'summarizable_type',
    'summarizable_id',
    'kind',
    'status',
    'content',
    'sections',
    'model',
    'prompt_version',
    'usage',
    'error',
    'requested_by',
])]
class ReportSummary extends Model implements HasQueryBuilderCapabilities
{
    use BelongsToTenant;
    /** @use HasFactory<ReportSummaryFactory> */
    use HasFactory;
    use HasModelPermissions;
    use HasULID;
    use SoftDeletes;

    public const INCLUDES = ['summarizable'];

    public const SORTS = ['created_at'];

    protected function casts(): array
    {
        return [
            'summarizable_type' => PRFMorphType::class,
            'kind' => PRFReportSummaryKind::class,
            'status' => PRFProcessingStatus::class,
            'sections' => 'array',
            'usage' => 'array',
        ];
    }

    /**
     * @return array<int, AllowedFilter>
     */
    public static function filters(): array
    {
        return [
            AllowedFilter::exact('kind'),
            AllowedFilter::exact('status'),
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function summarizable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
