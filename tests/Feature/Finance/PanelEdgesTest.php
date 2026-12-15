<?php

use App\Enums\PRFFinancialAccountType;
use App\Enums\PRFLedgerFlow;
use App\Enums\PRFMembershipType;
use App\Exceptions\LedgerLineOwnerDeleted;
use App\Exceptions\OpeningBalanceReplaced;
use App\Filament\Resources\AccountingEvents\Pages\ViewAccountingEvent;
use App\Filament\Resources\AccountingEvents\RelationManagers\RefundsRelationManager;
use App\Filament\Resources\AccountTransfers\Pages\ListAccountTransfers;
use App\Filament\Resources\FinancialAccounts\Pages\EditFinancialAccount;
use App\Filament\Resources\FinancialAccounts\Pages\ListFinancialAccounts;
use App\Filament\Resources\LedgerEntries\Pages\ListLedgerEntries;
use App\Filament\Resources\LedgerEntries\Pages\ReceiptIncome;
use App\Filament\Resources\LedgerEntries\Pages\ViewLedgerEntry;
use App\Filament\Resources\LedgerEntries\RelationManagers\ReceiptDeliveriesRelationManager;
use App\Filament\Resources\Members\Pages\EditMember;
use App\Filament\Resources\Members\RelationManagers\MembershipsRelationManager;
use App\Filament\Resources\Pledges\Pages\EditPledge;
use App\Filament\Resources\Pledges\RelationManagers\PledgeInstallmentsRelationManager;
use App\Filament\Resources\Requisitions\RequisitionResource;
use App\Jobs\AccountTransfer\CreateJob as CreateTransferJob;
use App\Jobs\FinancialAccount\SetOpeningBalanceJob;
use App\Jobs\LedgerEntry\CreateJob as CreateLedgerEntryJob;
use App\Jobs\Pledge\RecordInstallmentJob;
use App\Jobs\Requisition\ApproveJob;
use App\Models\AccountingEvent;
use App\Models\FinancialAccount;
use App\Models\LedgerEntry;
use App\Models\Membership;
use App\Models\Pledge;
use App\Models\PledgeInstallment;
use App\Models\ReceiptDelivery;
use App\Models\Refund;
use App\Models\Requisition;
use App\Models\Role;
use App\Models\User;
use App\Services\Finance\ChartOfAccounts;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->chart = app(ChartOfAccounts::class);
    $this->paybill = $this->chart->account(PRFFinancialAccountType::PAYBILL);
    $this->bank = $this->chart->account(PRFFinancialAccountType::BANK);
    Filament::setCurrentPanel('admin');
});

function receiptedInstallment(): PledgeInstallment
{
    return RecordInstallmentJob::dispatchSync([
        'pledge_ulid' => Pledge::factory()->create()->ulid,
        'amount' => 5_000,
        'financial_account_ulid' => test()->paybill->ulid,
        'send_receipt' => false,
    ]);
}

function receiptedIncome(array $data = []): LedgerEntry
{
    return CreateLedgerEntryJob::dispatchSync([
        'financial_account_ulid' => test()->paybill->ulid,
        'ledger_category_ulid' => test()->chart->category('income.member_subscription')->ulid,
        'amount' => 500,
        'transacted_on' => today()->toDateString(),
        ...$data,
    ]);
}

function yearlyMembership(bool $approved = false): Membership
{
    return Membership::factory()->create([
        'type' => PRFMembershipType::YEARLY_MEMBER,
        'approved' => $approved,
        'amount' => 500,
    ]);
}

function memberships(Membership $membership)
{
    return Livewire::test(MembershipsRelationManager::class, [
        'ownerRecord' => $membership->member,
        'pageClass' => EditMember::class,
    ]);
}

it('removes and restores an instalment\'s line with it', function () {
    $installment = receiptedInstallment();
    $line = $installment->ledgerEntry()->sole();

    $installment->delete();
    $this->assertSoftDeleted($line);

    $installment->restore();
    $this->assertNotSoftDeleted($line);
});

it('keeps an instalment\'s line when removing the instalment fails', function () {
    $installment = receiptedInstallment();
    $line = $installment->ledgerEntry()->sole();
    PledgeInstallment::deleted(fn() => throw new RuntimeException('Delete failed'));

    expect(fn() => $installment->delete())->toThrow(RuntimeException::class, 'Delete failed');

    $this->assertNotSoftDeleted($installment);
    $this->assertNotSoftDeleted($line);
});

it('keeps the line of a force-deleted instalment deleted', function () {
    $installment = receiptedInstallment();
    $line = $installment->ledgerEntry()->sole();

    $installment->forceDelete();

    $this->assertSoftDeleted($line);
    expect(fn() => LedgerEntry::withTrashed()->find($line->id)->restore())->toThrow(LedgerLineOwnerDeleted::class);
});

it('refuses restoring the line of a deleted refund', function () {
    $refund = Refund::factory()->create();
    $line = LedgerEntry::factory()->create(['refund_id' => $refund->id]);
    $refund->delete();

    expect(fn() => LedgerEntry::withTrashed()->find($line->id)->restore())->toThrow(LedgerLineOwnerDeleted::class);
    $this->assertSoftDeleted($line);
});

it('refuses restoring the line of a deleted transfer', function () {
    $transfer = CreateTransferJob::dispatchSync([
        'from_financial_account_ulid' => $this->paybill->ulid,
        'to_financial_account_ulid' => $this->bank->ulid,
        'amount' => 1_000,
        'transferred_on' => today()->toDateString(),
    ]);
    $line = $transfer->ledgerEntries()->firstOrFail();
    $transfer->delete();

    expect(fn() => LedgerEntry::withTrashed()->find($line->id)->restore())->toThrow(LedgerLineOwnerDeleted::class);
});

/**
 * A user whose one role holds only the given permissions.
 */
function actingWithOnly(string ...$permissions): void
{
    actingAsTenantUser([]);
    $role = Role::create(['name' => 'panel edges ' . Str::random(8), 'guard_name' => 'web']);
    $role->givePermissionTo($permissions);
    auth()->user()->assignRole($role);
}

function actingAsInstallmentKeeper(): void
{
    actingWithOnly(PledgeInstallment::permission('viewAny'), PledgeInstallment::permission('delete'));
}

function bulkDeleteInstallments(Pledge $pledge, array $installments)
{
    return Livewire::test(PledgeInstallmentsRelationManager::class, [
        'ownerRecord' => $pledge,
        'pageClass' => EditPledge::class,
    ])
        ->selectTableRecords(array_map(fn(PledgeInstallment $installment) => $installment->getKey(), $installments))
        ->callAction(TestAction::make('delete')->table()->bulk());
}

it('lets an instalment with no cashbook line be bulk deleted without the cashbook permission', function () {
    $pledge = Pledge::factory()->create();
    $installment = PledgeInstallment::factory()->create(['pledge_id' => $pledge->id]);
    actingAsInstallmentKeeper();

    bulkDeleteInstallments($pledge, [$installment])->assertNotified('Deleted 1');

    $this->assertSoftDeleted($installment);
});

it('keeps an instalment in the cashbook from someone without the cashbook permission', function () {
    $receipted = receiptedInstallment();
    $plain = PledgeInstallment::factory()->create(['pledge_id' => $receipted->pledge_id]);
    actingAsInstallmentKeeper();

    bulkDeleteInstallments($receipted->pledge, [$receipted, $plain])->assertNotified(
        'Skipped 1: in the cashbook, ask the treasurer',
    );

    $this->assertNotSoftDeleted($receipted);
    $this->assertNotSoftDeleted($receipted->ledgerEntry()->sole());
    $this->assertSoftDeleted($plain);
});

it('unapproves a membership when its fee line goes, and approves it when it returns', function () {
    $membership = yearlyMembership();
    $line = receiptedIncome(['membership_ulid' => $membership->ulid]);
    expect($membership->fresh()->approved)->toBeTrue();

    $line->delete();
    expect($membership->fresh()->approved)->toBeFalse();

    LedgerEntry::withTrashed()->find($line->id)->restore();
    expect($membership->fresh()->approved)->toBeTrue();
});

it('does not approve a membership receipted below its price', function () {
    $membership = yearlyMembership();

    receiptedIncome(['membership_ulid' => $membership->ulid, 'amount' => 200]);

    expect($membership->fresh())->approved->toBeFalse()->amount->toBe(200);
});

it('offers to receipt the fee while a membership has no fee line', function () {
    $membership = yearlyMembership(approved: true);
    actingAsTenantUser(['super admin']);

    memberships($membership)->assertActionVisible(TestAction::make('receipt_fee')->table($membership));

    receiptedIncome(['membership_ulid' => $membership->ulid]);

    memberships($membership)->assertActionHidden(TestAction::make('receipt_fee')->table($membership));
});

it('offers to receipt the rest of a fee paid in part', function () {
    $membership = yearlyMembership();
    actingAsTenantUser(['super admin']);

    receiptedIncome(['membership_ulid' => $membership->ulid, 'amount' => 200]);

    memberships($membership)->assertActionVisible(TestAction::make('receipt_fee')->table($membership));

    receiptedIncome(['membership_ulid' => $membership->ulid, 'amount' => 300]);

    memberships($membership)->assertActionHidden(TestAction::make('receipt_fee')->table($membership));
});

it('settles a membership from the stored row, not a stale copy', function () {
    $membership = yearlyMembership();
    $stale = Membership::query()->findOrFail($membership->id);
    $membership->update(['approved' => true]);

    $stale->settleFee(keepApproval: true);

    expect($membership->fresh()->approved)->toBeTrue();
});

it('takes whole shillings for a membership fee', function () {
    $membership = yearlyMembership();
    actingAsTenantUser(['super admin']);

    memberships($membership)->callAction(TestAction::make('receipt_fee')->table($membership), [
        'financial_account_ulid' => $this->paybill->ulid,
        'amount' => '10.5',
    ])->assertHasActionErrors(['amount']);
});

it('replaces the opening balance instead of adding to it', function () {
    actingAsTenantUser(['super admin']);
    $page = Livewire::test(ListFinancialAccounts::class);

    foreach ([50_000, 40_000] as $amount) {
        $page->callAction(TestAction::make('set_opening_balance')->table($this->paybill), [
            'financial_account_ulid' => $this->paybill->ulid,
            'transacted_on' => today()->startOfYear()->toDateString(),
            'amount' => $amount,
        ])->assertNotified('Opening balance recorded');
    }

    expect($this->paybill->fresh()->balance)->toBe(40_000);
});

it('keeps the header opening balance behind the cashbook permission', function () {
    actingWithOnly(FinancialAccount::permission('viewAny'), FinancialAccount::permission('create'));

    Livewire::test(ListFinancialAccounts::class)->assertActionHidden('set_opening_balance');
});

it('offers force delete on the edit page only for an account without lines', function () {
    actingAsTenantUser(['super admin']);
    $empty = FinancialAccount::factory()->create();
    $used = FinancialAccount::factory()->create();
    LedgerEntry::factory()->for($used)->create();

    Livewire::test(EditFinancialAccount::class, ['record' => $used->getRouteKey()])->assertActionHidden('forceDelete');
    Livewire::test(EditFinancialAccount::class, ['record' => $empty->getRouteKey()])->assertActionVisible(
        'forceDelete',
    );
});

it('hides editing a deleted transfer', function () {
    $transfer = CreateTransferJob::dispatchSync([
        'from_financial_account_ulid' => $this->paybill->ulid,
        'to_financial_account_ulid' => $this->bank->ulid,
        'amount' => 1_000,
        'transferred_on' => today()->toDateString(),
    ]);
    $transfer->delete();
    actingAsTenantUser(['super admin']);

    Livewire::test(ListAccountTransfers::class)
        ->filterTable('trashed', true)
        ->assertActionHidden(TestAction::make('edit')->table($transfer));
});

it('says why a refund could not be recorded', function () {
    FinancialAccount::query()->where('type', PRFFinancialAccountType::PAYBILL)->update(['is_active' => false]);
    $event = AccountingEvent::factory()->create();
    actingAsTenantUser(['super admin']);

    Livewire::test(RefundsRelationManager::class, ['ownerRecord' => $event, 'pageClass' => ViewAccountingEvent::class])
        ->callAction(TestAction::make('create')->table(), [
            'amount' => 500,
            'confirmation_message' => 'QWE123 Confirmed.',
        ])
        ->assertNotified('Refund not recorded');

    expect(Refund::query()->count())->toBe(0);
});

it('says why someone without a member profile cannot approve', function () {
    $requisition = Requisition::factory()->create();
    $user = User::factory()->create();

    $approved = RequisitionResource::attempt(fn() => ApproveJob::dispatchSync($requisition->ulid, [], $user->id));

    expect($approved)->toBeFalse();
    Notification::assertNotified('Your login has no member profile, so you cannot do this.');
});

it('says so when the receipt PDF cannot be made', function () {
    $line = receiptedIncome();
    Http::fake(['*/forms/chromium/convert/*' => Http::response('down', 503)]);
    actingAsTenantUser(['super admin']);

    Livewire::test(ListLedgerEntries::class)
        ->callAction(TestAction::make('print_pdf')->table($line))
        ->assertNotified('Receipt not downloaded');
});

it('says so when a receipt is resent for a deleted line', function () {
    $line = receiptedIncome();
    $delivery = ReceiptDelivery::factory()->create(['ledger_entry_id' => $line->id]);
    $line->delete();
    actingAsTenantUser(['super admin']);

    Livewire::test(ReceiptDeliveriesRelationManager::class, [
        'ownerRecord' => $line,
        'pageClass' => ViewLedgerEntry::class,
    ])
        ->callAction(TestAction::make('resend')->table($delivery))
        ->assertNotified('Receipt not resent');
});

it('refuses a pledge together with a membership on the receipt form', function () {
    actingAsTenantUser(['super admin']);

    Livewire::test(ReceiptIncome::class)
        ->fillForm([
            'pledge_ulid' => Pledge::factory()->create()->ulid,
            'membership_ulid' => yearlyMembership()->ulid,
        ])
        ->call('create')
        ->assertHasFormErrors(['membership_ulid']);
});

it('keeps the amount entered when a Friend membership is picked', function () {
    $friend = Membership::factory()->create(['type' => PRFMembershipType::FRIEND, 'approved' => false]);
    actingAsTenantUser(['super admin']);

    Livewire::test(ReceiptIncome::class)
        ->fillForm(['amount' => 300])
        ->set('data.membership_ulid', $friend->ulid)
        ->assertFormSet(['amount' => 300]);
});

it('counts only money received towards a membership fee', function () {
    $membership = yearlyMembership();
    LedgerEntry::factory()->payment()->create(['membership_id' => $membership->id, 'amount' => 500]);

    receiptedIncome(['membership_ulid' => $membership->ulid, 'amount' => 200]);

    expect($membership->fresh())->approved->toBeFalse()->amount->toBe(200);
});

it('keeps imported opening balances of earlier years without counting them twice', function () {
    $lastYear = LedgerEntry::factory()->create([
        'financial_account_id' => $this->paybill->id,
        'ledger_category_id' => $this->chart->openingBalance()->id,
        'flow' => PRFLedgerFlow::RECEIPT,
        'amount' => 500,
        'transacted_on' => today()->subYear()->startOfYear(),
        'source_key' => 'import:last-year',
    ]);
    $thisYear = LedgerEntry::factory()->create([
        'financial_account_id' => $this->paybill->id,
        'ledger_category_id' => $this->chart->openingBalance()->id,
        'flow' => PRFLedgerFlow::RECEIPT,
        'amount' => 300,
        'transacted_on' => today()->startOfYear(),
        'source_key' => 'import:this-year',
    ]);

    SetOpeningBalanceJob::dispatchSync([
        'financial_account_ulid' => $this->paybill->ulid,
        'amount' => 1_000,
        'transacted_on' => today()->startOfYear()->toDateString(),
    ]);

    $this->assertNotSoftDeleted($lastYear);
    $this->assertSoftDeleted($thisYear);
    expect($this->paybill->fresh()->balance)->toBe(1_000);
});

it('posts nothing when the books already carry the opening balance', function () {
    LedgerEntry::factory()->create([
        'financial_account_id' => $this->paybill->id,
        'ledger_category_id' => $this->chart->openingBalance()->id,
        'flow' => PRFLedgerFlow::RECEIPT,
        'amount' => 1_000,
        'transacted_on' => today()->subYear()->startOfYear(),
        'source_key' => 'import:last-year',
    ]);

    $line = SetOpeningBalanceJob::dispatchSync([
        'financial_account_ulid' => $this->paybill->ulid,
        'amount' => 1_000,
        'transacted_on' => today()->startOfYear()->toDateString(),
    ]);

    expect($line)->toBeNull()->and($this->paybill->fresh()->balance)->toBe(1_000);
});

it('refuses restoring an opening balance that was set again', function () {
    $setOpening = fn(int $amount): ?LedgerEntry => SetOpeningBalanceJob::dispatchSync([
        'financial_account_ulid' => $this->paybill->ulid,
        'amount' => $amount,
        'transacted_on' => today()->startOfYear()->toDateString(),
    ]);
    $first = $setOpening(100);
    $setOpening(200);

    expect(fn() => LedgerEntry::withTrashed()->find($first->id)->restore())->toThrow(OpeningBalanceReplaced::class);
    expect($this->paybill->fresh()->balance)->toBe(200);
});

it('refuses restoring a deleted opening balance once it was set again', function () {
    $setOpening = fn(int $amount): ?LedgerEntry => SetOpeningBalanceJob::dispatchSync([
        'financial_account_ulid' => $this->paybill->ulid,
        'amount' => $amount,
        'transacted_on' => today()->startOfYear()->toDateString(),
    ]);
    $first = $setOpening(100);
    $first->delete();
    $setOpening(200);

    expect(fn() => LedgerEntry::withTrashed()->find($first->id)->restore())->toThrow(OpeningBalanceReplaced::class);
    expect($this->paybill->fresh()->balance)->toBe(200);
});

it('restores an opening balance that was only deleted', function () {
    $line = SetOpeningBalanceJob::dispatchSync([
        'financial_account_ulid' => $this->paybill->ulid,
        'amount' => 100,
        'transacted_on' => today()->startOfYear()->toDateString(),
    ]);
    $line->delete();

    LedgerEntry::withTrashed()->find($line->id)->restore();

    expect($this->paybill->fresh()->balance)->toBe(100);
});
