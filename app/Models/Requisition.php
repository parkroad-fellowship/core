<?php

namespace App\Models;

use App\Contracts\HasQueryBuilderCapabilities;
use App\Enums\PRFApprovalStatus;
use App\Enums\PRFPaymentMethod;
use App\Enums\PRFResponsibleDesk;
use App\Exceptions\RequisitionLocked;
use App\Helpers\Utils;
use App\Models\Concerns\HasModelPermissions;
use App\Models\Concerns\HasULID;
use Database\Factories\RequisitionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\QueryBuilder\AllowedFilter;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

#[Fillable([
    'ulid',
    'member_id',
    'accounting_event_id',
    'requisition_date',
    'responsible_desk',
    'appointed_approver_id',
    'remarks',
    'total_amount',
    'approval_status',
    'approval_notes',
    'approved_by',
    'approved_at',
    'rejected_at',
    'review_requested_at',
    'charge_suggestion_discarded_at',
    'paid_out_notified_at',
    'approval_notified_at',
    'paid_outside_ledger_at',
    'payout_confirmed_due_at',
])]
class Requisition extends Model implements HasQueryBuilderCapabilities
{
    use BelongsToTenant;
    /** @use HasFactory<RequisitionFactory> */
    use HasFactory;
    use HasModelPermissions;
    use HasULID;
    use LogsActivity;
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'requisition_date' => 'date',
            'review_requested_at' => 'date',
            'responsible_desk' => PRFResponsibleDesk::class,
            'total_amount' => 'integer',
            'approval_status' => PRFApprovalStatus::class,
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'charge_suggestion_discarded_at' => 'datetime',
            'paid_out_notified_at' => 'datetime',
            'approval_notified_at' => 'datetime',
            'paid_outside_ledger_at' => 'datetime',
            'payout_confirmed_due_at' => 'datetime',
        ];
    }

    /**
     * Holders of the reject permission, and the appointed approver if they may approve.
     */
    public function canBeRejectedBy(User $user): bool
    {
        if ($user->can(self::permission('reject'))) {
            return true;
        }

        $memberId = $user->member?->id;

        return (
            $memberId !== null
            && $memberId === $this->appointed_approver_id
            && $user->can(self::permission('approve'))
        );
    }

    public const INCLUDES = [
        'member',
        'appointedApprover',
        'approvedBy',
        'accountingEvent',
        'requisitionItems',
        'requisitionItems.expenseCategory',
        'paymentInstruction',
    ];

    public const SORTS = ['created_at', 'updated_at', 'requisition_date'];

    /**
     * @return array<int, AllowedFilter>
     */
    public static function filters(): array
    {
        return [
            AllowedFilter::callback('appointed_approver_ulid', function ($query, $value) {
                $query->where('appointed_approver_id', Member::query()->select('id')->where('ulid', $value)->limit(1));
            }),
            AllowedFilter::callback('accounting_event_ulid', function ($query, $value) {
                $query->where(
                    'accounting_event_id',
                    AccountingEvent::query()->select('id')->where('ulid', $value)->limit(1),
                );
            }),
            AllowedFilter::callback('member_ulid', function ($query, $value) {
                $query->where('member_id', Member::query()->select('id')->where('ulid', $value)->limit(1));
            }),
            AllowedFilter::callback('approval_status', function ($query, $value) {
                $query->where('approval_status', $value);
            }),
            AllowedFilter::callback('approval_statuses', function ($query, $value) {
                $query->whereIn('approval_status', Arr::wrap($value));
            }),
            AllowedFilter::callback('responsible_desk', function ($query, $value) {
                $query->where('responsible_desk', $value);
            }),
            AllowedFilter::callback('responsible_desks', function ($query, $value) {
                $query->whereIn('responsible_desk', Arr::wrap($value));
            }),
            AllowedFilter::callback('requisition_date', function ($query, $value) {
                $query->whereDate('requisition_date', $value);
            }),
            AllowedFilter::callback('awaiting_payout', function (Builder $query, $value) {
                if (filter_var($value, FILTER_VALIDATE_BOOL)) {
                    $query->awaitingDisbursement();
                }
            }),
        ];
    }

    /**
     * Members to tell about a decision on this requisition: the appointed approver, whoever
     * approved or rejected it, and the responsible desk (optionally the treasurer's desk and
     * the requester too). Desk addresses match members by either email.
     *
     * @return Collection<int, Member>
     */
    public function stakeholders(
        bool $includeRequester = false,
        bool $includeTreasury = false,
        ?int $formerApproverId = null,
    ): Collection {
        $memberIds = collect([$this->appointed_approver_id, $this->approved_by, $formerApproverId])
            ->when($includeRequester, fn($ids) => $ids->push($this->member_id))
            ->filter()
            ->unique();

        $deskEmails = collect(Utils::getDeskEmails($this->responsible_desk))
            ->when($includeTreasury, fn($emails) => $emails->merge(Utils::getDeskEmails(
                PRFResponsibleDesk::TREASURER_DESK,
            )))
            ->filter()
            ->unique();

        return Member::query()
            ->where(
                fn($query) => $query
                    ->whereIn('id', $memberIds)
                    ->orWhereIn('email', $deskEmails)
                    ->orWhereIn('personal_email', $deskEmails),
            )
            ->get()
            ->unique('id')
            ->values();
    }

    /**
     * The M-PESA number being paid, in E.164. Bank, paybill and till payments have none.
     */
    public function payeePhone(): ?string
    {
        $instruction = $this->paymentInstruction;

        return $instruction?->payment_method === PRFPaymentMethod::MPESA
            ? Utils::toE164($instruction->mpesa_phone_number)
            : null;
    }

    /**
     * The member whose number is being paid. Numbers are stored as typed, so both sides are
     * normalised before they are compared.
     */
    public function payeeMember(): ?Member
    {
        $phone = $this->payeePhone();

        if ($phone === null) {
            return null;
        }

        $id = Member::query()
            ->whereNotNull('phone_number')
            ->select(['id', 'phone_number'])
            ->orderBy('id')
            ->cursor()
            ->first(fn(Member $member) => Utils::toE164($member->phone_number) === $phone)
            ?->id;

        return $id === null ? null : Member::query()->find($id);
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function appointedApprover(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'appointed_approver_id');
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'approved_by');
    }

    /**
     * @return BelongsTo<AccountingEvent, $this>
     */
    public function accountingEvent(): BelongsTo
    {
        return $this->belongsTo(AccountingEvent::class);
    }

    /**
     * @return HasMany<RequisitionItem, $this>
     */
    public function requisitionItems(): HasMany
    {
        return $this->hasMany(RequisitionItem::class);
    }

    /**
     * @return HasOne<PaymentInstruction, $this>
     */
    public function paymentInstruction(): HasOne
    {
        return $this->hasOne(PaymentInstruction::class);
    }

    /**
     * Approved with money still to be paid out: no live cashbook line yet. Requisitions approved
     * before the cashbook existed, or marked as paid before it (by an import or by hand), were paid
     * out in the imported history, so they are left out, unless the treasurer said it is not paid yet.
     *
     * @param  Builder<Requisition>  $query
     */
    #[Scope]
    protected function awaitingDisbursement(Builder $query): void
    {
        $cashbookStarted = FinancialAccount::withTrashed()->min('created_at') ?? now();

        $query
            ->where('approval_status', PRFApprovalStatus::APPROVED)
            ->where('total_amount', '>', 0)
            ->whereNull('paid_outside_ledger_at')
            ->where(
                fn(Builder $approved) => $approved
                    ->where('approved_at', '>=', $cashbookStarted)
                    ->orWhereNotNull('payout_confirmed_due_at'),
            )
            ->whereNotExists(
                fn(QueryBuilder $entries) => $entries
                    ->select(DB::raw('1'))
                    ->from('ledger_entries')
                    ->whereColumn('ledger_entries.requisition_id', 'requisitions.id')
                    ->whereNull('ledger_entries.deleted_at'),
            );
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults();
    }

    /**
     * The total is always the sum of the live items, and the payment instruction pays that total.
     * The row is locked so two items saved at once cannot leave the earlier sum behind.
     */
    public function recalculateTotal(): void
    {
        DB::transaction(function (): void {
            $requisition = self::query()->withTrashed()->lockForUpdate()->find($this->getKey());

            if ($requisition === null) {
                return;
            }

            $total = (int) $requisition->requisitionItems()->sum('total_price');

            $requisition->update(['total_amount' => $total]);
            $requisition->paymentInstruction?->update(['amount' => $total]);

            $this->total_amount = $total;
            $this->syncOriginalAttribute('total_amount');
        });
    }

    /**
     * Call first thing inside the transaction that writes an item or payment details. The rows stay
     * locked until it commits, so an approval cannot slip in between this check and the write.
     *
     * @throws RequisitionLocked
     */
    public static function lockForChange(int ...$ids): void
    {
        $requisitions = self::query()
            ->withTrashed()
            ->whereKey($ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // Not each(): throw_if returns false for an open requisition, which would end the loop.
        foreach ($requisitions as $requisition) {
            throw_if($requisition->approval_status === PRFApprovalStatus::APPROVED, RequisitionLocked::class);
        }
    }

    public function canBeRecalled(): bool
    {
        // Approved, and the money has not gone out yet.
        return $this->approval_status === PRFApprovalStatus::APPROVED && !$this->isPaidOut();
    }

    /**
     * The payout of this amount removed from the cashbook during the current approval, if any.
     */
    public function removedPayout(?int $financialAccountId = null): ?LedgerEntry
    {
        return LedgerEntry::onlyTrashed()
            ->where('source_key', "requisition:{$this->id}:disbursement")
            ->where('amount', (int) $this->total_amount)
            ->where('deleted_at', '>=', $this->approved_at ?? $this->created_at)
            ->when($financialAccountId !== null, fn(Builder $lines) => $lines->where(
                'financial_account_id',
                $financialAccountId,
            ))
            ->first();
    }

    /**
     * What a removed payout said, for recording it again as it was. Empty when there is none.
     *
     * @return array{}|array{financial_account_ulid: string|null, charge: int, reference: string|null, paid_on: string}
     */
    public function removedPayoutValues(?LedgerEntry $payout = null): array
    {
        $payout ??= $this->removedPayout();

        if ($payout === null) {
            return [];
        }

        $charge = LedgerEntry::onlyTrashed()->where('source_key', "requisition:{$this->id}:charge")->first();
        $account = $payout->financialAccount()->first();

        return [
            'financial_account_ulid' => $account?->ulid,
            'charge' => $charge->amount ?? 0,
            'reference' => $payout->reference,
            'paid_on' => $payout->transacted_on->toDateString(),
        ];
    }

    /**
     * A live cashbook line, or the mark for a payout made before the cashbook.
     */
    public function isPaidOut(): bool
    {
        return $this->paid_outside_ledger_at !== null || $this->ledgerEntries()->exists();
    }

    /**
     * Cashbook lines for this requisition's payout (disbursement and charge).
     *
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /**
     * The first live cashbook line of the payout, which says when and from which account.
     *
     * @return HasOne<LedgerEntry, $this>
     */
    public function payout(): HasOne
    {
        return $this->hasOne(LedgerEntry::class)->oldestOfMany();
    }
}
