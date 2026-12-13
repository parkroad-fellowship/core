<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFPledgeInstallmentMethod;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use App\Observers\PledgeInstallmentObserver;
use Database\Factories\PledgeInstallmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\QueryBuilder\AllowedFilter;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A single recorded fulfillment against a pledge. This is the follow-through
 * history for a pledge and works for members as well as unregistered givers
 * (the pledge is the identity).
 *
 */
#[Fillable([
    'pledge_id',
    'amount',
    'fulfilled_on',
    'method',
    'payment_id',
    'notes',
    'recorded_by',
])]
#[ObservedBy(PledgeInstallmentObserver::class)]
class PledgeInstallment extends Model implements HasQueryBuilderCapabilities
{
    use BelongsToTenant;
    /** @use HasFactory<PledgeInstallmentFactory> */
    use HasFactory;
    use HasModelPermissions;
    use HasULID;
    use LogsActivity;
    use SoftDeletes;

    public const INCLUDES = [
        'pledge',
        'payment',
        'recordedBy',
    ];

    public const SORTS = ['created_at', 'fulfilled_on'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'method' => PRFPledgeInstallmentMethod::class,
            'fulfilled_on' => 'date',
        ];
    }

    /**
     * @return array<int, AllowedFilter>
     */
    public static function filters(): array
    {
        return [
            AllowedFilter::exact('ulid'),
            AllowedFilter::exact('method'),
            AllowedFilter::callback('pledge_ulid', function ($query, string $value) {
                $query->where('pledge_id', Pledge::query()->select('id')->where('ulid', $value)->limit(1));
            }),
        ];
    }

    public function pledge(): BelongsTo
    {
        return $this->belongsTo(Pledge::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * In one transaction with the cashbook line the observer removes with it.
     */
    public function delete(): ?bool
    {
        return DB::transaction(fn(): ?bool => parent::delete());
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable();
    }

    /**
     * The cashbook line for this installment (none for legacy manual entries).
     *
     * @return HasOne<LedgerEntry, $this>
     */
    public function ledgerEntry(): HasOne
    {
        return $this->hasOne(LedgerEntry::class);
    }
}
