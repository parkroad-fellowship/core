<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFActiveStatus;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use Database\Factories\CohortFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

#[Fillable([
    'ulid',
    'title',
    'slug',
    'start_date',
    'is_active',
])]
class Cohort extends Model implements HasQueryBuilderCapabilities
{
    use BelongsToTenant;
    /** @use HasFactory<CohortFactory> */
    use HasFactory;
    use HasModelPermissions;
    /** Both traits bind routes; HasULID keeps ULID validation because slugs are not self-healing. */
    use HasSlug, HasULID {
        HasULID::resolveRouteBindingQuery insteadof HasSlug;
    }
    use LogsActivity;
    use SoftDeletes;

    public const INCLUDES = [
        'cohortMissions',
        'cohortLetters',
    ];

    public const SORTS = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'is_active' => PRFActiveStatus::class,
        ];
    }

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()->generateSlugsFrom('title')->saveSlugsTo('slug');
    }

    /**
     * @return HasMany<CohortMission, $this>
     */
    public function cohortMissions(): HasMany
    {
        return $this->hasMany(CohortMission::class);
    }

    /**
     * @return HasMany<CohortLetter, $this>
     */
    public function cohortLetters(): HasMany
    {
        return $this->hasMany(CohortLetter::class);
    }

    public static function filters(): array
    {
        return [];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults();
    }
}
