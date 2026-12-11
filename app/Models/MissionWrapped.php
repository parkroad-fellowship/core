<?php

namespace App\Models;

use App\AI\AIPrompt;
use App\AI\Prompts\Summaries\WrappedNarrativePrompt;
use App\Contracts\HasAISummaryContext;
use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFProcessingStatus;
use App\Enums\PRFReportSummaryKind;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use App\Observers\MissionWrappedObserver;
use App\Services\Wrapped\WrappedData;
use Database\Factories\MissionWrappedFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Spatie\QueryBuilder\AllowedFilter;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * One frozen version of a member's year on the field. Once completed, its figures, narrative and file
 * are never rewritten; a newer version is a new row.
 *
 * @property string $ulid
 * @property string $tenant_id
 * @property int $member_id
 * @property int $year
 * @property PRFProcessingStatus|null $status Null only on an unsaved preview.
 * @property bool $with_narrative
 * @property array<string, mixed>|null $data
 * @property string|null $narrative
 * @property string|null $file_path
 * @property string|null $error
 * @property \Illuminate\Support\Carbon|null $completed_at
 */
#[Fillable([
    'member_id',
    'year',
    'status',
    'with_narrative',
    'data',
    'narrative',
    'file_path',
    'error',
    'completed_at',
    'requested_by',
])]
#[ObservedBy(MissionWrappedObserver::class)]
#[Table('mission_wrappeds')]
class MissionWrapped extends Model implements HasQueryBuilderCapabilities, HasAISummaryContext
{
    use BelongsToTenant;
    /** @use HasFactory<MissionWrappedFactory> */
    use HasFactory;
    use HasModelPermissions;
    use HasULID;
    use SoftDeletes;

    public const INCLUDES = ['member'];

    public const SORTS = ['created_at', 'updated_at', 'year', 'completed_at'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'status' => PRFProcessingStatus::class,
            'with_narrative' => 'boolean',
            'data' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return array<int, AllowedFilter>
     */
    public static function filters(): array
    {
        return [
            AllowedFilter::callback('member_ulid', function (Builder $query, mixed $value): void {
                $query->where('member_id', Member::query()->select('id')->where('ulid', $value)->limit(1));
            }),
            AllowedFilter::exact('year'),
            AllowedFilter::exact('status'),
        ];
    }

    /**
     * An unsaved record for showing live figures. It has no ULID and no status.
     */
    public static function preview(Member $member, int $year, WrappedData $data): self
    {
        $preview = new self([
            'member_id' => $member->id,
            'year' => $year,
            'data' => $data->toArray(),
        ]);

        return $preview->setRelation('member', $member);
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return MorphMany<ReportSummary, $this>
     */
    public function reportSummaries(): MorphMany
    {
        return $this->morphMany(ReportSummary::class, 'summarizable');
    }

    public function wrappedData(): ?WrappedData
    {
        return $this->data === null ? null : WrappedData::fromArray($this->data);
    }

    /**
     * Only the supporter-safe figures: what the model writes ends up on the public page.
     */
    public function summaryContext(PRFReportSummaryKind $kind): array
    {
        return $this->wrappedData()?->supporterSafe() ?? [];
    }

    public function summaryPrompt(PRFReportSummaryKind $kind, array $context): AIPrompt
    {
        return WrappedNarrativePrompt::for($context);
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(config()->string('filesystems.default'));
    }

    public function storagePath(): string
    {
        return "mission-wrappeds/{$this->tenant_id}/{$this->ulid}.pdf";
    }

    public function isReady(): bool
    {
        return $this->status === PRFProcessingStatus::COMPLETED && $this->file_path !== null;
    }

    /**
     * The public page. The signed link does not expire.
     */
    public function shareURL(): string
    {
        return URL::signedRoute('wrapped.show', ['tenant' => $this->tenant_id, 'ulid' => $this->ulid]);
    }

    /**
     * The stored PDF. The signed link does not expire.
     */
    public function pdfURL(): string
    {
        return URL::signedRoute('wrapped.pdf', ['tenant' => $this->tenant_id, 'ulid' => $this->ulid]);
    }
}
