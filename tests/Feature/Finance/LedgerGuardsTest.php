<?php

use App\Enums\PRFFinancialAccountType;
use App\Filament\Resources\LedgerEntries\Pages\ListLedgerEntries;
use App\Jobs\AccountTransfer\CreateJob as CreateTransferJob;
use App\Jobs\LedgerEntry\UpdateJob;
use App\Models\FinancialAccount;
use App\Models\LedgerEntry;
use App\Models\Pledge;
use App\Models\PledgeInstallment;
use App\Models\Refund;
use App\Models\Requisition;
use App\Services\Finance\ChartOfAccounts;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->chart = app(ChartOfAccounts::class);
    $this->paybill = $this->chart->account(PRFFinancialAccountType::PAYBILL);
    $this->bank = $this->chart->account(PRFFinancialAccountType::BANK);
});

function assertLineIsKept(LedgerEntry $line): void
{
    actingAsTenantUser()
        ->deleteJson(route('api.ledger-entries.destroy', $line->ulid))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'line_has_owner');

    test()->assertNotSoftDeleted($line);
}

it('refuses deleting one side of a transfer', function () {
    $transfer = CreateTransferJob::dispatchSync([
        'from_financial_account_ulid' => $this->paybill->ulid,
        'to_financial_account_ulid' => $this->bank->ulid,
        'amount' => 50_000,
        'transferred_on' => today()->toDateString(),
    ]);

    assertLineIsKept($transfer->ledgerEntries()->firstOrFail());
});

it('refuses deleting a refund\'s line', function () {
    $refund = Refund::factory()->create();

    assertLineIsKept(LedgerEntry::factory()->create(['refund_id' => $refund->id]));
});

it('lets the treasurer delete a mistaken requisition payout line', function () {
    $line = LedgerEntry::factory()->create(['requisition_id' => Requisition::factory()->create()->id]);

    actingAsTenantUser()->deleteJson(route('api.ledger-entries.destroy', $line->ulid))->assertNoContent();

    $this->assertSoftDeleted($line);
});

it('refuses deleting a pledge instalment line', function () {
    $installment = PledgeInstallment::factory()->create(['pledge_id' => Pledge::factory()->create()->id]);

    assertLineIsKept(LedgerEntry::factory()->create(['pledge_installment_id' => $installment->id]));
});

it('lets a line go once the record that owned it is deleted', function () {
    $installment = PledgeInstallment::factory()->create(['pledge_id' => Pledge::factory()->create()->id]);
    $line = LedgerEntry::factory()->create(['pledge_installment_id' => $installment->id]);
    $installment->delete();

    actingAsTenantUser()->deleteJson(route('api.ledger-entries.destroy', $line->ulid))->assertNoContent();

    $this->assertSoftDeleted($line);
});

it('skips owned lines in the bulk delete and says how many', function () {
    $owned = LedgerEntry::factory()->create([
        'refund_id' => Refund::factory()->create()->id,
        'transacted_on' => today(),
    ]);
    $free = LedgerEntry::factory()->create(['transacted_on' => today()]);
    Filament::setCurrentPanel('admin');
    actingAsTenantUser(['super admin']);

    Livewire::test(ListLedgerEntries::class)
        ->selectTableRecords([$owned->getKey(), $free->getKey()])
        ->callAction(TestAction::make('delete')->table()->bulk())
        ->assertNotified('Deleted 1, skipped 1');

    $this->assertNotSoftDeleted($owned);
    $this->assertSoftDeleted($free);
});

it('refuses editing an auto-posted line from the web job too', function () {
    $line = LedgerEntry::factory()->create(['amount' => 5_000, 'source_key' => 'payment:1:gift']);

    expect(fn() => UpdateJob::dispatchSync(['amount' => 500], $line->ulid))->toThrow(ValidationException::class);

    actingAsTenantUser()->patchJson(route('api.ledger-entries.update', $line->ulid), [
        'amount' => 500,
    ])->assertJsonValidationErrors('ulid');

    expect($line->fresh()->amount)->toBe(5_000);
});

it('refuses deleting an account that has lines', function () {
    $account = FinancialAccount::factory()->create();
    LedgerEntry::factory()->for($account)->create();

    actingAsTenantUser()
        ->deleteJson(route('api.financial-accounts.destroy', $account->ulid))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'account_has_lines');

    $this->assertNotSoftDeleted($account);
});
