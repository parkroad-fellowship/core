<?php

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFFinancialAccountType;
use App\Exceptions\RequisitionPayoutNotRestorable;
use App\Filament\Resources\LedgerEntries\LedgerEntryResource;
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
use App\Services\Finance\Ledger;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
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
    // Quietly, as a row deleted before instalments took their lines with them.
    $installment->deleteQuietly();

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

function paidOutRequisition(): Requisition
{
    $requisition = Requisition::factory()->create([
        'approval_status' => PRFApprovalStatus::APPROVED,
        'approved_at' => now(),
        'total_amount' => 6_000,
    ]);
    app(Ledger::class)->postDisbursement($requisition, test()->bank, charge: 78);

    return $requisition;
}

function payoutLine(Requisition $requisition, string $part): LedgerEntry
{
    return LedgerEntry::withTrashed()->where('source_key', "requisition:{$requisition->id}:{$part}")->sole();
}

it('deletes the charge with its payout and restores both', function () {
    $requisition = paidOutRequisition();

    actingAsTenantUser()
        ->deleteJson(route('api.ledger-entries.destroy', payoutLine($requisition, 'disbursement')->ulid))
        ->assertNoContent();

    $this->assertSoftDeleted(payoutLine($requisition, 'charge'));

    payoutLine($requisition, 'disbursement')->restore();

    $this->assertNotSoftDeleted(payoutLine($requisition, 'disbursement'));
    $this->assertNotSoftDeleted(payoutLine($requisition, 'charge'));
});

it('lets the charge be deleted on its own', function () {
    $requisition = paidOutRequisition();

    payoutLine($requisition, 'charge')->delete();

    $this->assertNotSoftDeleted(payoutLine($requisition, 'disbursement'));
});

it('takes both lines in a bulk delete of both', function () {
    $requisition = paidOutRequisition();
    Filament::setCurrentPanel('admin');
    actingAsTenantUser(['super admin']);

    LedgerEntryResource::deleteUnowned(LedgerEntry::query()->where('requisition_id', $requisition->id)->get());

    expect(LedgerEntry::query()->where('requisition_id', $requisition->id)->count())->toBe(0);
});

it('refuses to restore a payout line', function (array $change) {
    $requisition = paidOutRequisition();
    payoutLine($requisition, 'disbursement')->delete();
    $requisition->update($change);

    expect(fn() => payoutLine($requisition, 'disbursement')->restore())->toThrow(RequisitionPayoutNotRestorable::class);
    $this->assertSoftDeleted(payoutLine($requisition, 'disbursement'));
})->with([
    'recalled' => [['approval_status' => PRFApprovalStatus::RECALLED]],
    'marked as paid before the cashbook' => [['paid_outside_ledger_at' => '2026-01-01 00:00:00']],
]);

it('counts a line refused during a bulk restore as skipped and goes on', function () {
    $refused = LedgerEntry::factory()->create(['transacted_on' => today()]);
    $restored = LedgerEntry::factory()->create(['transacted_on' => today()]);
    $refused->delete();
    $restored->delete();
    LedgerEntry::restoring(function (LedgerEntry $entry) use ($refused): void {
        if ($entry->is($refused)) {
            throw new RequisitionPayoutNotRestorable();
        }
    });

    LedgerEntryResource::restoreAllowed(LedgerEntry::onlyTrashed()->whereKey([$refused->id, $restored->id])->get());

    Notification::assertNotified('Skipped 1');
    $this->assertSoftDeleted($refused);
    $this->assertNotSoftDeleted($restored);
});

it('refuses to restore a payout line when another payout is live', function () {
    $requisition = paidOutRequisition();
    payoutLine($requisition, 'disbursement')->delete();
    LedgerEntry::factory()->create(['requisition_id' => $requisition->id]);

    expect(fn() => payoutLine($requisition, 'disbursement')->restore())->toThrow(RequisitionPayoutNotRestorable::class);
});
