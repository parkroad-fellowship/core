<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFLedgerFlow;
use App\Enums\PRFMembershipType;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

#[Fillable([
    'ulid',
    'member_id',
    'spiritual_year_id',
    'type',
    'approved',
    'amount',
])]
class Membership extends Model implements HasQueryBuilderCapabilities
{
    use BelongsToTenant;
    /** @use HasFactory<MembershipFactory> */
    use HasFactory;
    use HasModelPermissions;
    use HasULID;
    use LogsActivity;
    use SoftDeletes;

    public const INCLUDES = [
        'member',
        'spiritualYear',
    ];

    public const SORTS = ['created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'approved' => 'boolean',
            'type' => PRFMembershipType::class,
        ];
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return BelongsTo<SpiritualYear, $this>
     */
    public function spiritualYear(): BelongsTo
    {
        return $this->belongsTo(SpiritualYear::class);
    }

    /**
     * Brings the membership in line with the fee lines in the cashbook: approved once they cover
     * the price. `keepApproval` leaves an approval given by hand in place when money comes in.
     * The row is locked so concurrent fee edits settle one after the other. A no-key lock, as two
     * receipts being inserted each already hold the key share their foreign key takes.
     */
    public function settleFee(bool $keepApproval = false): void
    {
        DB::transaction(function () use ($keepApproval): void {
            static::withTrashed()->whereKey($this->id)->lock('for no key update')->first();
            $this->refresh();

            $paid = $this->feePaid();
            $price = $this->type?->getPrice() ?? 0;

            $this->update([
                'amount' => $paid > 0 ? $paid : $price,
                'approved' => $paid > 0 && $paid >= $price || $keepApproval && $this->approved,
            ]);
        });
    }

    /**
     * What the fee lines in the cashbook add up to.
     */
    public function feePaid(): int
    {
        return (int) LedgerEntry::query()
            ->where('membership_id', $this->id)
            ->where('flow', PRFLedgerFlow::RECEIPT)
            ->sum('amount');
    }

    /**
     * Whether the fee is still (partly) unpaid.
     */
    public function owesFee(): bool
    {
        $paid = $this->feePaid();

        return $paid === 0 || $paid < ($this->type?->getPrice() ?? 0);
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
