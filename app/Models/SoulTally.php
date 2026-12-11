<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFSoulDecisionType;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use Database\Factories\SoulTallyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\QueryBuilder\AllowedFilter;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * The total number of people who made one kind of decision at a mission, named souls included.
 *
 * @property string $ulid
 * @property PRFSoulDecisionType $decision_type
 * @property int $count
 * @property ?string $notes
 * @property-read int $named_souls_count
 * @property-read ?Mission $mission
 */
#[Fillable([
    'ulid',
    'mission_id',
    'decision_type',
    'count',
    'notes',
])]
class SoulTally extends Model implements HasQueryBuilderCapabilities
{
    use BelongsToTenant;
    /** @use HasFactory<SoulTallyFactory> */
    use HasFactory;
    use HasModelPermissions;
    use HasULID;
    use LogsActivity;
    use SoftDeletes;

    public const INCLUDES = [
        'mission',
    ];

    public const SORTS = ['created_at', 'updated_at', 'count'];

    /** @var list<string> */
    protected $withCount = ['namedSouls'];

    protected function casts(): array
    {
        return [
            'decision_type' => PRFSoulDecisionType::class,
            'count' => 'integer',
        ];
    }

    /**
     * @return array<int, string|AllowedFilter>
     */
    public static function filters(): array
    {
        return [
            AllowedFilter::callback('mission_ulid', function ($query, $value) {
                $query->where('mission_id', Mission::query()->select('id')->where('ulid', $value)->limit(1));
            }),
            AllowedFilter::exact('decision_type'),
        ];
    }

    /**
     * @return BelongsTo<Mission, $this>
     */
    public function mission(): BelongsTo
    {
        return $this->belongsTo(Mission::class);
    }

    /**
     * Count-only relation: the column comparison only resolves inside withCount's subquery.
     *
     * @return HasMany<Soul, $this>
     */
    public function namedSouls(): HasMany
    {
        return $this->hasMany(Soul::class, 'mission_id', 'mission_id')->whereColumn(
            'souls.decision_type',
            'soul_tallies.decision_type',
        );
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults();
    }
}
