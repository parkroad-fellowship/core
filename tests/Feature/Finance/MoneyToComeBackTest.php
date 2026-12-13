<?php

use App\Enums\PRFEntryType;
use App\Enums\PRFFinancialAccountType;
use App\Enums\PRFLedgerCategoryKind;
use App\Enums\PRFReconciliationStatus;
use App\Jobs\Refund\CreateJob as CreateRefundJob;
use App\Models\AccountingEvent;
use App\Models\AllocationEntry;
use App\Models\FinancialAccount;
use App\Models\LedgerEntry;
use App\Models\Member;
use App\Models\Refund;
use App\Services\Finance\AccountabilityRow;
use App\Services\Finance\AccountabilityService;
use App\Services\Finance\ChartOfAccounts;
use Illuminate\Support\Carbon;

function refundFor(AccountingEvent $event, int $amount): Refund
{
    return CreateRefundJob::dispatchSync([
        'accounting_event_ulid' => $event->ulid,
        'amount' => $amount,
        'confirmation_message' => 'QWE123 Confirmed',
    ]);
}

function accountabilityOf(AccountingEvent $event): AccountabilityRow
{
    return app(AccountabilityService::class)->row($event->fresh());
}

it('a mission refunded as the app instructs reaches zero', function () {
    $event = AccountingEvent::factory()->create();
    AllocationEntry::factory()->for($event)->credit(2_000)->create();
    AllocationEntry::factory()->for($event)->debit(1_200)->create();

    expect($event->fresh()->amount_to_refund)->toBe(790);

    refundFor($event, 790);

    $row = accountabilityOf($event);

    expect($row->refundCharges)
        ->toBe(10)
        ->and($row->balance())
        ->toBe(0)
        ->and($row->status())
        ->toBe(PRFReconciliationStatus::FULLY_ACCOUNTED);
});

it('settles a refund that carried no charge of its own', function () {
    $event = AccountingEvent::factory()->create();
    AllocationEntry::factory()->for($event)->credit(105)->create();

    $refund = refundFor($event, 100);
    $row = accountabilityOf($event);

    expect($refund->charge)
        ->toBe(0)
        ->and($refund->deficit_amount)
        ->toBe(0)
        ->and($row->refundCharges)
        ->toBe(5)
        ->and($row->balance())
        ->toBe(0);
});

it('asks for the extra charges of split refunds, as the deficit does', function () {
    $event = AccountingEvent::factory()->create();
    AllocationEntry::factory()->for($event)->credit(800)->create();

    foreach (range(1, 5) as $ignored) {
        $last = refundFor($event, 150);
    }

    $row = accountabilityOf($event);

    expect($last->deficit_amount)->toBe(55)->and($row->balance())->toBe(55)->and($row->refundCharges)->toBe(-5);
});

it('dates cash from a patron on the day it came in and records who entered it', function () {
    $event = AccountingEvent::factory()->create();
    $tenant = createOrGetTenant();
    $user = tenantUser($tenant);
    $receivedOn = Carbon::today()->subDays(3)->toDateString();

    test()
        ->actingAs($user)
        ->withHeaders(tenantHeaders($tenant))
        ->postJson(route('api.allocation-entries.add-token'), [
            'accounting_event_ulid' => $event->ulid,
            'member_ulid' => Member::factory()->create()->ulid,
            'entry_type' => PRFEntryType::CREDIT->value,
            'unit_cost' => 2_000,
            'confirmation_message' => 'Cash',
            'narration' => 'Appreciation',
            'financial_account_ulid' => app(ChartOfAccounts::class)->account(PRFFinancialAccountType::CASH)->ulid,
            'received_on' => $receivedOn,
        ])
        ->assertSuccessful();

    $line = LedgerEntry::query()->where('accounting_event_id', $event->id)->sole();

    expect($line->transacted_on->toDateString())->toBe($receivedOn)->and($line->recorded_by)->toBe($user->id);
});

it('counts cash from patrons towards what must come back', function () {
    $event = AccountingEvent::factory()->create(['name' => 'Ruthimitu Girls', 'due_date' => '2026-03-08']);
    AllocationEntry::factory()->for($event)->credit(20_000)->create();
    AllocationEntry::factory()->for($event)->debit(17_850)->create();
    $token = AllocationEntry::factory()->for($event)->token(2_000)->create();

    actingAsTenantUser()
        ->getJson(route('api.finance.to-come-back'))
        ->assertOk()
        ->assertJsonPath('data.0.accounting_event.ulid', $event->ulid)
        ->assertJsonPath('data.0.name', 'Ruthimitu Girls')
        ->assertJsonPath('data.0.date', '2026-03-08')
        ->assertJsonPath('data.0.paid_out', 20_000)
        ->assertJsonPath('data.0.spent', 17_850)
        ->assertJsonPath('data.0.cash_from_patrons', 2_000)
        ->assertJsonPath('data.0.refunded', 0)
        ->assertJsonPath('data.0.refund_charges', 0)
        ->assertJsonPath('data.0.still_to_come', 4_150)
        ->assertJsonFragment(['ulid' => $token->member->ulid, 'full_name' => $token->member->full_name])
        ->assertJsonPath('meta.count', 1)
        ->assertJsonPath('meta.total', 4_150);
});

it('does not count the same patron cash twice across two refunds', function () {
    $event = AccountingEvent::factory()->create();
    AllocationEntry::factory()->for($event)->token(2_000)->create();

    refundFor($event, 1_500);
    refundFor($event, 1_500);

    $received = fn(PRFLedgerCategoryKind $kind): int => (int) LedgerEntry::query()
        ->where('accounting_event_id', $event->id)
        ->ofKind($kind)
        ->sum('amount');

    expect($received(PRFLedgerCategoryKind::INCOME))
        ->toBe(2_000)
        ->and($received(PRFLedgerCategoryKind::REFUND))
        ->toBe(1_000);
});

it('a cancelled mission refunded in full is settled', function () {
    $event = AccountingEvent::factory()->create();
    AllocationEntry::factory()->for($event)->credit(800)->create();

    // The whole amount, the charge paid from their own pocket: not "over-refunded".
    refundFor($event, 800);

    $row = accountabilityOf($event);

    expect($row->balance())
        ->toBe(0)
        ->and($row->status())
        ->toBe(PRFReconciliationStatus::FULLY_ACCOUNTED)
        ->and($row->remarks())
        ->toBe('Fully accounted');
});

it('dates the cashbook line on the day the money came in', function () {
    $event = AccountingEvent::factory()->create();
    $receivedOn = Carbon::today()->subDays(3)->toDateString();

    actingAsTenantUser()->postJson(route('api.refunds.store'), [
        'accounting_event_ulid' => $event->ulid,
        'amount' => 500,
        'confirmation_message' => 'QWE123 Confirmed',
        'received_on' => $receivedOn,
    ])->assertSuccessful();

    expect(LedgerEntry::query()->where('accounting_event_id', $event->id)->sole()->transacted_on->toDateString())
        ->toBe($receivedOn);
});

it('records who entered it', function () {
    $event = AccountingEvent::factory()->create();
    $tenant = createOrGetTenant();
    $user = tenantUser($tenant);

    test()->actingAs($user)->withHeaders(tenantHeaders($tenant))->postJson(route('api.refunds.store'), [
        'accounting_event_ulid' => $event->ulid,
        'amount' => 500,
        'confirmation_message' => 'QWE123 Confirmed',
    ])->assertSuccessful();

    $line = LedgerEntry::query()->where('accounting_event_id', $event->id)->sole();

    expect($line->recorded_by)->toBe($user->id)->and($line->transacted_on->isToday())->toBeTrue();
});

it('says so when there is no account to receive the refund', function () {
    $event = AccountingEvent::factory()->create();
    app(ChartOfAccounts::class)->account(PRFFinancialAccountType::PAYBILL);
    FinancialAccount::query()
        ->where('type', PRFFinancialAccountType::PAYBILL)
        ->get()
        ->each(fn(FinancialAccount $account) => $account->update(['is_active' => false]));

    actingAsTenantUser()->postJson(route('api.refunds.store'), [
        'accounting_event_ulid' => $event->ulid,
        'amount' => 500,
        'confirmation_message' => 'QWE123 Confirmed',
    ])->assertStatus(422)->assertJsonPath('code', 'no_account');

    expect(Refund::query()->count())->toBe(0);
});

it('names who was given money without a requisition', function () {
    $event = AccountingEvent::factory()->create();
    $credit = AllocationEntry::factory()->for($event)->credit(1_000)->create(['requisition_id' => null]);

    actingAsTenantUser()
        ->getJson(route('api.finance.to-come-back'))
        ->assertOk()
        ->assertJsonPath('data.0.still_to_come', 1_000)
        ->assertJsonPath('data.0.members', [[
            'ulid' => $credit->member->ulid,
            'full_name' => $credit->member->full_name,
        ]]);
});

it('leaves out missions with nothing to come back', function () {
    $spent = AccountingEvent::factory()->create();
    AllocationEntry::factory()->for($spent)->credit(1_000)->create();
    AllocationEntry::factory()->for($spent)->debit(1_000)->create();

    $overspent = AccountingEvent::factory()->create();
    AllocationEntry::factory()->for($overspent)->credit(1_000)->create();
    AllocationEntry::factory()->for($overspent)->debit(1_500)->create();

    AccountingEvent::factory()->create();

    actingAsTenantUser()
        ->getJson(route('api.finance.to-come-back'))
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.total', 0);
});

it('hides money to come back from people who cannot see the cashbook', function () {
    actingAsTenantUser(['member'])->getJson(route('api.finance.to-come-back'))->assertForbidden();
});
