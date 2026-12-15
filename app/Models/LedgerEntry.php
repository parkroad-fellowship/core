<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFApprovalStatus;
use App\Enums\PRFDeliveryStatus;
use App\Enums\PRFLedgerCategoryKind;
use App\Enums\PRFLedgerChannel;
use App\Enums\PRFLedgerFlow;
use App\Exceptions\LedgerLineOwnerDeleted;
use App\Exceptions\OpeningBalanceReplaced;
use App\Exceptions\RequisitionPayoutNotRestorable;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use App\Models\Concerns\MatchesPhoneNumbers;
use Database\Factories\LedgerEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedInclude;
use Spatie\QueryBuilder\Includes\IncludeInterface;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * One line of the treasurer's cashbook: money into or out of a financial account.
 *
 * Every shilling that moves is here — keyed in by the treasurer (offline income, expenses, charges)
 * or auto-posted from the app (Paystack gifts, disbursements, refunds, tokens). Amounts are whole KES
 * and always positive; `flow` gives the direction.
 */
#[Fillable([
    'ulid',
    'financial_account_id',
    'ledger_category_id',
    'flow',
    'channel',
    'amount',
    'transacted_on',
    'counterparty',
    'description',
    'reference',
    'receipt_number',
    'member_id',
    'giver_email',
    'giver_phone',
    'accounting_event_id',
    'payment_id',
    'pledge_installment_id',
    'membership_id',
    'requisition_id',
    'refund_id',
    'allocation_entry_id',
    'account_transfer_id',
    'ledger_import_id',
    'source_key',
    'import_row_key',
    'import_fingerprint',
    'recorded_by',
])]
class LedgerEntry extends Model implements HasQueryBuilderCapabilities
{
    use BelongsToTenant;
    /** @use HasFactory<LedgerEntryFactory> */
    use HasFactory;
    use HasModelPermissions;
    use HasULID;
    use LogsActivity;
    use MatchesPhoneNumbers;
    use SoftDeletes {
        restore as restoreRow;
    }

    public const INCLUDES = [
        'financialAccount',
        'ledgerCategory',
        'member',
        'accountingEvent',
        'receiptDeliveries',
    ];

    public const SORTS = ['created_at', 'updated_at', 'transacted_on', 'amount'];

    /**
     * The records that own lines: foreign key => [model, start of the source keys it posts].
     */
    private const OWNERS = [
        'account_transfer_id' => [AccountTransfer::class, 'transfer:'],
        'refund_id' => [Refund::class, 'refund:'],
        'pledge_installment_id' => [PledgeInstallment::class, 'pledge_installment:'],
    ];

    /**
     * The relations in INCLUDES, plus `thankYou`: not a relation, only a request for the resource
     * to prepare the message to the giver.
     *
     * @return array<int, string|AllowedInclude>
     */
    public static function includes(): array
    {
        return [
            ...self::INCLUDES,
            AllowedInclude::custom('thankYou', new class implements IncludeInterface {
                public function __invoke(Builder $query, string $include): void
                {
                    // What the message is written from.
                    $query->with(['ledgerCategory', 'member']);
                }
            }),
        ];
    }

    /**
     * A requisition's payout and its transfer charge go and come back together, and a membership
     * stays in step with the fee lines receipted against it.
     */
    protected static function booted(): void
    {
        static::deleted(function (LedgerEntry $entry): void {
            if ($entry->isPayout()) {
                $entry->chargeLine()?->delete();
            }
        });

        static::restoring(function (LedgerEntry $entry): void {
            $refusal = $entry->restoreRefusal();

            if ($refusal !== null) {
                throw $refusal;
            }
        });

        // A restore saves the line, so it is covered here too.
        static::saved(function (LedgerEntry $entry): void {
            if ($entry->wasRecentlyCreated) {
                $entry->settleMembership(keepApproval: true);
            } elseif ($entry->wasChanged(['amount', 'flow', 'deleted_at'])) {
                $entry->settleMembership();
            }
        });

        static::deleted(function (LedgerEntry $entry): void {
            $entry->settleMembership();
        });

        static::restored(function (LedgerEntry $entry): void {
            if ($entry->isPayout()) {
                $entry->chargeLine(trashed: true)?->restore();
            }
        });
    }

    /**
     * Stop standing for a workbook row, before being taken off the books for good: a later import
     * neither matches this line nor is blocked by its source key.
     */
    public function forgetImportedRow(): void
    {
        $this->updateQuietly([
            'source_key' => "replaced:{$this->id}",
            'import_row_key' => null,
            'import_fingerprint' => null,
        ]);
    }

    /**
     * In one transaction with whatever the line takes with it.
     */
    public function delete(): ?bool
    {
        return DB::transaction(fn(): ?bool => parent::delete());
    }

    public function restore(): bool
    {
        return DB::transaction(fn(): bool => (bool) $this->restoreRow());
    }

    /**
     * Queried rather than read off the relation, which lines loaded in bulk may not lazy load.
     */
    private function settleMembership(bool $keepApproval = false): void
    {
        if ($this->membership_id !== null) {
            $this->membership()->first()?->settleFee($keepApproval);
        }
    }

    public function isPayout(): bool
    {
        return (
            $this->requisition_id !== null
            && $this->source_key === "requisition:{$this->requisition_id}:disbursement"
        );
    }

    private function chargeLine(bool $trashed = false): ?self
    {
        return self::query()
            ->when($trashed, fn(Builder $query) => $query->onlyTrashed())
            ->where('source_key', "requisition:{$this->requisition_id}:charge")
            ->first();
    }

    public function canBeRestored(): bool
    {
        return $this->restoreRefusal() === null;
    }

    /**
     * Why a deleted line must stay deleted, or null when it may come back.
     */
    public function restoreRefusal(): ?RuntimeException
    {
        if ($this->isReplacedOpening()) {
            return new OpeningBalanceReplaced();
        }

        if ($this->hasDeletedOwner()) {
            return new LedgerLineOwnerDeleted();
        }

        return $this->isAwaitedByRequisition() ? null : new RequisitionPayoutNotRestorable();
    }

    /**
     * An opening line set again by hand, or superseded by an import, has a replacement on the books.
     */
    private function isReplacedOpening(): bool
    {
        return (
            str_starts_with((string) $this->source_key, 'replaced:')
            && $this->ledgerCategory()->value('kind') === PRFLedgerCategoryKind::OPENING_BALANCE
        );
    }

    /**
     * A force-deleted owner leaves no id behind, only the source key it posted under.
     */
    private function hasDeletedOwner(): bool
    {
        foreach (self::OWNERS as $column => [$owner, $prefix]) {
            $gone = $this->{$column} === null
                ? str_starts_with((string) $this->source_key, $prefix)
                : $owner::query()->whereKey($this->{$column})->doesntExist();

            if ($gone) {
                return true;
            }
        }

        return false;
    }

    /**
     * A requisition's line comes back only while the requisition is still waiting for it: approved,
     * not marked as paid before the cashbook, and with no other payout. A charge also needs its
     * payout line to be live.
     */
    private function isAwaitedByRequisition(): bool
    {
        if ($this->requisition_id === null) {
            return true;
        }

        $requisition = Requisition::query()->lockForUpdate()->find($this->requisition_id);

        if (
            $requisition === null
            || $requisition->approval_status !== PRFApprovalStatus::APPROVED
            || $requisition->paid_outside_ledger_at !== null
        ) {
            return false;
        }

        $payoutKey = "requisition:{$this->requisition_id}:disbursement";
        $chargeKey = "requisition:{$this->requisition_id}:charge";
        $liveKeys = self::query()
            ->where('requisition_id', $this->requisition_id)
            ->whereKeyNot($this->getKey())
            ->pluck('source_key');

        if ($this->source_key === $chargeKey) {
            return $liveKeys->all() === [$payoutKey];
        }

        return $liveKeys->reject(fn(?string $key): bool => $key === $chargeKey)->isEmpty();
    }

    protected function casts(): array
    {
        return [
            'flow' => PRFLedgerFlow::class,
            'channel' => PRFLedgerChannel::class,
            'amount' => 'integer',
            'transacted_on' => 'date',
        ];
    }

    /**
     * Whether a transfer, refund or pledge instalment that still exists owns this line.
     * A line whose owner has been deleted is nobody's, and can be removed on its own. A requisition
     * payout is not owned: removing its line is how the treasurer corrects a mistaken payout.
     */
    public function hasOwner(): bool
    {
        foreach (self::OWNERS as $column => [$owner]) {
            if ($this->{$column} !== null && $owner::query()->whereKey($this->{$column})->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, AllowedFilter>
     */
    public static function filters(): array
    {
        return [
            AllowedFilter::exact('flow'),
            AllowedFilter::exact('channel'),
            AllowedFilter::callback('financial_account_ulid', function ($query, $value) {
                $query->where('financial_account_id', FinancialAccount::query()->select('id')->where('ulid', $value));
            }),
            AllowedFilter::callback('ledger_category_ulid', function ($query, $value) {
                $query->where('ledger_category_id', LedgerCategory::query()->select('id')->where('ulid', $value));
            }),
            AllowedFilter::callback('kind', function ($query, $value) {
                $query->whereHas('ledgerCategory', fn($category) => $category->where('kind', $value));
            }),
            AllowedFilter::callback('from', fn($query, $value) => $query->whereDate('transacted_on', '>=', $value)),
            AllowedFilter::callback('to', fn($query, $value) => $query->whereDate('transacted_on', '<=', $value)),
            AllowedFilter::exact('receipt_number'),
            AllowedFilter::callback('to_thank', function (Builder $query, $value) {
                if (filter_var($value, FILTER_VALIDATE_BOOL)) {
                    $query->toThank();
                }
            }),
        ];
    }

    /**
     * @return BelongsTo<FinancialAccount, $this>
     */
    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class);
    }

    /**
     * @return BelongsTo<LedgerCategory, $this>
     */
    public function ledgerCategory(): BelongsTo
    {
        return $this->belongsTo(LedgerCategory::class);
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return BelongsTo<AccountingEvent, $this>
     */
    public function accountingEvent(): BelongsTo
    {
        return $this->belongsTo(AccountingEvent::class);
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * @return BelongsTo<PledgeInstallment, $this>
     */
    public function pledgeInstallment(): BelongsTo
    {
        return $this->belongsTo(PledgeInstallment::class);
    }

    /**
     * @return BelongsTo<Membership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /**
     * @return BelongsTo<Requisition, $this>
     */
    public function requisition(): BelongsTo
    {
        return $this->belongsTo(Requisition::class);
    }

    /**
     * @return BelongsTo<Refund, $this>
     */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }

    /**
     * @return BelongsTo<AllocationEntry, $this>
     */
    public function allocationEntry(): BelongsTo
    {
        return $this->belongsTo(AllocationEntry::class);
    }

    /**
     * @return BelongsTo<AccountTransfer, $this>
     */
    public function accountTransfer(): BelongsTo
    {
        return $this->belongsTo(AccountTransfer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * @return HasMany<ReceiptDelivery, $this>
     */
    public function receiptDeliveries(): HasMany
    {
        return $this->hasMany(ReceiptDelivery::class);
    }

    /**
     * @param  Builder<LedgerEntry>  $query
     */
    #[Scope]
    protected function ofKind(Builder $query, PRFLedgerCategoryKind ...$kinds): void
    {
        $query->whereHas('ledgerCategory', fn(Builder $category) => $category->whereIn('kind', array_map(
            fn(PRFLedgerCategoryKind $kind) => $kind->value,
            $kinds,
        )));
    }

    /**
     * @param  Builder<LedgerEntry>  $query
     */
    #[Scope]
    protected function between(Builder $query, Carbon $from, Carbon $to): void
    {
        $query->whereBetween('transacted_on', [$from->toDateString(), $to->toDateString()]);
    }

    /**
     * Receipted income whose giver has not been sent anything. A failed send does not count.
     * Refund and token lines are receipted too, but are our own money moving, not a gift.
     *
     * @param  Builder<LedgerEntry>  $query
     */
    #[Scope]
    protected function toThank(Builder $query): void
    {
        $query
            ->whereNotNull('receipt_number')
            ->whereNull('refund_id')
            ->whereNull('allocation_entry_id')
            ->whereDoesntHave('receiptDeliveries', fn(Builder $deliveries) => $deliveries->where(
                'status',
                '!=',
                PRFDeliveryStatus::FAILED->value,
            ));
    }

    /**
     * @param  Builder<LedgerEntry>  $query
     */
    #[Scope]
    protected function fromPhone(Builder $query, string $e164): void
    {
        $this->wherePhoneDigits($query, 'giver_phone', $e164);
    }

    /**
     * Receipted income (never refunds, transfers or opening balances).
     */
    public function isIncome(): bool
    {
        return $this->flow === PRFLedgerFlow::RECEIPT && $this->ledgerCategory?->kind === PRFLedgerCategoryKind::INCOME;
    }

    /**
     * Positive for money in, negative for money out.
     *
     * @return Attribute<int, never>
     */
    protected function signedAmount(): Attribute
    {
        return Attribute::get(fn(): int => $this->amount * $this->flow->sign());
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }
}
