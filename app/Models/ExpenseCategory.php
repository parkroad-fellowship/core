<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFActiveStatus;
use App\Enums\PRFEntryType;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use Database\Factories\ExpenseCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\QueryBuilder\AllowedFilter;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

#[Fillable([
    'ulid',
    'name',
    'description',
    'is_active',
    'is_per_person',
])]
class ExpenseCategory extends Model implements HasQueryBuilderCapabilities
{
    /** @use HasFactory<ExpenseCategoryFactory> */
    use HasFactory;
    use BelongsToTenant;
    use HasModelPermissions;
    use HasULID;
    use LogsActivity;
    use SoftDeletes {
        forceDelete as private softDeletesForceDelete;
    }

    protected function casts(): array
    {
        return [
            'is_per_person' => 'boolean',
            'is_active' => PRFActiveStatus::class,
        ];
    }

    /**
     * The database cascade would remove the items silently and leave requisition totals stale, so
     * they are removed through the model first.
     */
    protected static function booted(): void
    {
        static::forceDeleting(function (ExpenseCategory $expenseCategory): void {
            RequisitionItem::query()
                ->withTrashed()
                ->where('expense_category_id', $expenseCategory->id)
                ->get()
                ->each->forceDelete();
        });
    }

    /**
     * In one transaction, so a category still referenced by spending keeps its requisition items.
     */
    public function forceDelete(): ?bool
    {
        return DB::transaction(fn(): ?bool => $this->softDeletesForceDelete());
    }

    public const INCLUDES = [
        'expenses',
    ];

    public const SORTS = ['created_at', 'updated_at'];

    public static function filters(): array
    {
        return [
            AllowedFilter::callback('status_key', function ($query, $value): void {
                $query->where('is_active', $value);
            }),
            AllowedFilter::callback('status_keys', function ($query, $value): void {
                $query->whereIn('is_active', Arr::wrap($value));
            }),
        ];
    }

    /**
     * @return HasMany<AllocationEntry, $this>
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(AllocationEntry::class)->where('entry_type', PRFEntryType::DEBIT);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults();
    }
}
