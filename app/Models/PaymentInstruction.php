<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFPaymentMethod;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\QueryBuilder\AllowedFilter;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

#[Fillable([
    'ulid',
    'requisition_id',
    'payment_method',
    'recipient_name',
    'reference',
    'mpesa_phone_number',
    'bank_name',
    'bank_account_number',
    'bank_account_name',
    'bank_branch',
    'bank_swift_code',
    'paybill_number',
    'paybill_account_number',
    'till_number',
    'amount',
])]
class PaymentInstruction extends Model implements HasQueryBuilderCapabilities
{
    use BelongsToTenant;
    use HasModelPermissions;
    use HasULID;
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'payment_method' => PRFPaymentMethod::class,
            'mpesa_phone_number' => 'integer',
            'bank_account_number' => 'integer',
            'paybill_number' => 'integer',
            'till_number' => 'integer',
            'amount' => 'integer',
        ];
    }

    /**
     * The amount is never taken from whoever wrote the record: it is the requisition's stored total.
     * Summing the items is left to their observer, so that editing payment details cannot change a
     * total.
     */
    protected static function booted(): void
    {
        static::saving(function (PaymentInstruction $paymentInstruction): void {
            $total = Requisition::query()->withTrashed()->find($paymentInstruction->requisition_id)?->total_amount;

            if ($total !== null) {
                $paymentInstruction->amount = $total;
            }
        });
    }

    public const INCLUDES = [
        'requisition',
        'requisition.member',
        'requisition.accountingEvent',
    ];

    public const SORTS = ['created_at', 'updated_at', 'payment_method'];

    /**
     * @return array<int, AllowedFilter>
     */
    public static function filters(): array
    {
        return [
            AllowedFilter::callback('requisition_ulid', function ($query, $value) {
                $query->where('requisition_id', Requisition::query()->select('id')->where('ulid', $value)->limit(1));
            }),
            AllowedFilter::callback('payment_method', function ($query, $value) {
                $query->where('payment_method', $value);
            }),
            AllowedFilter::callback('recipient_name', function ($query, $value) {
                $query->where('recipient_name', 'like', '%' . $value . '%');
            }),
        ];
    }

    /**
     * @return BelongsTo<Requisition, $this>
     */
    public function requisition(): BelongsTo
    {
        return $this->belongsTo(Requisition::class);
    }
}
