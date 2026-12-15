<?php

use App\Enums\PRFEntryType;
use App\Enums\PRFFinancialAccountType;
use App\Enums\PRFPledgeInstallmentMethod;
use App\Enums\PRFReconciliationStatus;
use App\Enums\PRFResponsibleDesk;
use App\Filament\Pages\MonthlyAccountability;
use App\Filament\Resources\FinancialAccounts\Pages\EditFinancialAccount;
use App\Filament\Resources\LedgerCategories\Pages\EditLedgerCategory;
use App\Filament\Resources\LedgerEntries\Pages\RecordPayment;
use App\Models\AccountingEvent;
use App\Models\AllocationEntry;
use App\Models\LedgerEntry;
use App\Models\Member;
use App\Models\Pledge;
use App\Models\Refund;
use App\Services\Finance\ChartOfAccounts;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TenantReferenceDataSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

it('a member cannot choose the account a refund lands in', function () {
    $event = AccountingEvent::factory()->create();
    $chart = app(ChartOfAccounts::class);
    $payload = [
        'accounting_event_ulid' => $event->ulid,
        'amount' => 500,
        'confirmation_message' => 'QWE123 Confirmed',
    ];
    $member = actingAsTenantUser(['member']);

    $member->postJson(route('api.refunds.store'), [
        ...$payload,
        'financial_account_ulid' => $chart->account(PRFFinancialAccountType::BANK)->ulid,
    ])->assertJsonValidationErrors('financial_account_ulid');

    expect(Refund::query()->count())->toBe(0);

    $paybill = $chart->account(PRFFinancialAccountType::PAYBILL);
    $member->postJson(route('api.refunds.store'), [
        ...$payload,
        'financial_account_ulid' => $paybill->ulid,
    ])->assertSuccessful();

    expect(LedgerEntry::query()->where('accounting_event_id', $event->id)->sole()->financial_account_id)
        ->toBe($paybill->id);
});

it('the chair cannot post patron cash to an account', function () {
    $event = AccountingEvent::factory()->create();

    actingAsTenantUser(['chairperson', 'member'])->postJson(route('api.allocation-entries.add-token'), [
        'accounting_event_ulid' => $event->ulid,
        'member_ulid' => Member::factory()->create()->ulid,
        'entry_type' => PRFEntryType::CREDIT->value,
        'unit_cost' => 2_000,
        'confirmation_message' => 'Cash',
        'narration' => 'Appreciation',
        'financial_account_ulid' => app(ChartOfAccounts::class)->account(PRFFinancialAccountType::CASH)->ulid,
    ])->assertJsonValidationErrors('financial_account_ulid');

    expect(AllocationEntry::query()->count())->toBe(0)->and(LedgerEntry::query()->count())->toBe(0);
});

it('the chair cannot receipt a pledge installment into an account', function () {
    $pledge = Pledge::factory()->create();

    actingAsTenantUser(['chairperson', 'member'])->postJson(route('api.pledges.record-installment', $pledge->ulid), [
        'amount' => 1_000,
        'method' => PRFPledgeInstallmentMethod::CASH->value,
        'financial_account_ulid' => app(ChartOfAccounts::class)->account(PRFFinancialAccountType::CASH)->ulid,
    ])->assertJsonValidationErrors('financial_account_ulid');

    expect(LedgerEntry::query()->count())->toBe(0);
});

it('two tenants can each have an account named Paybill', function () {
    $tenant = tenant();

    // A second fellowship, seeded with the same account and category names.
    initTenancy(createTenant());
    new RolesAndPermissionsSeeder()->run();
    new TenantReferenceDataSeeder()->run();
    app(ChartOfAccounts::class)->account(PRFFinancialAccountType::PAYBILL);

    Filament::setCurrentPanel('admin');
    test()->actingAs(tenantUser($tenant, ['super admin']));
    $chart = app(ChartOfAccounts::class);

    Livewire::test(EditFinancialAccount::class, [
        'record' => $chart->account(PRFFinancialAccountType::PAYBILL)->ulid,
    ])
        ->fillForm(['identifier' => '123456'])
        ->call('save')
        ->assertHasNoFormErrors();

    Livewire::test(EditLedgerCategory::class, ['record' => $chart->transactionCosts()->ulid])
        ->call('save')
        ->assertHasNoFormErrors();
});

it('a desk secretary cannot mark their own mission fully accounted', function () {
    $event = AccountingEvent::factory()
        ->forDesk(PRFResponsibleDesk::MISSIONS_DESK)
        ->create(['due_date' => now()->startOfMonth()->subMonthNoOverflow()->toDateString()]);

    actingAsTenantUser(['missions secretary', 'member'])->patchJson(
        route('api.accounting-events.update', $event->ulid),
        [
            'reconciliation_status' => PRFReconciliationStatus::FULLY_ACCOUNTED->value,
        ],
    )->assertForbidden();

    Filament::setCurrentPanel('admin');

    Livewire::test(MonthlyAccountability::class)->assertActionHidden(TestAction::make('mark_accounted')->table($event));

    expect($event->fresh()->reconciliation_status)->toBe(PRFReconciliationStatus::PENDING);
});

it('recording a cash payment posts no M-PESA charge by default', function () {
    Filament::setCurrentPanel('admin');
    test()->actingAs(tenantUser(createOrGetTenant(), ['super admin']));
    $chart = app(ChartOfAccounts::class);
    $payment = [
        'financial_account_ulid' => $chart->account(PRFFinancialAccountType::CASH)->ulid,
        'ledger_category_ulid' => $chart->expenseFor(PRFResponsibleDesk::MISSIONS_DESK)->ulid,
        'amount' => 5_000,
        'counterparty' => 'Stationer',
    ];

    Livewire::test(RecordPayment::class)->fillForm($payment)->call('create')->assertHasNoFormErrors();

    expect(LedgerEntry::query()->count())->toBe(1);

    // Ticked: the charge is its own line.
    Livewire::test(RecordPayment::class)
        ->fillForm($payment)
        ->fillForm(['add_charge' => true])
        ->fillForm(['charge' => 57])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(LedgerEntry::query()->count())->toBe(3);
});
