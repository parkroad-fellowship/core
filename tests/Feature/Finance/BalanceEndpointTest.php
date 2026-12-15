<?php

use App\Enums\PRFFinancialAccountType;
use App\Models\FinancialAccount;
use App\Models\LedgerEntry;
use App\Models\Requisition;
use App\Services\Finance\ChartOfAccounts;

beforeEach(function () {
    $chart = app(ChartOfAccounts::class);
    $this->paybill = $chart->account(PRFFinancialAccountType::PAYBILL);
    $this->bank = $chart->account(PRFFinancialAccountType::BANK);
});

/**
 * @return array<string, mixed>
 */
function shownBalances(): array
{
    return actingAsTenantUser()
        ->getJson(route('api.finance.balances'))
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'accounts' => [['ulid', 'name', 'type', 'balance']],
                'total',
                'approved_not_paid_out',
                'as_at',
            ],
        ])
        ->json('data');
}

it('lists active accounts with ledger balances and the total', function () {
    LedgerEntry::factory()->create(['financial_account_id' => $this->paybill->id, 'amount' => 5_000]);
    LedgerEntry::factory()->payment()->create(['financial_account_id' => $this->paybill->id, 'amount' => 1_200]);
    LedgerEntry::factory()->create(['financial_account_id' => $this->bank->id, 'amount' => 700]);

    $shown = shownBalances();
    $accounts = collect($shown['accounts'])->keyBy('ulid');

    expect($accounts[$this->paybill->ulid]['balance'])->toBe(3_800);
    expect($accounts[$this->paybill->ulid]['type'])->toBe(PRFFinancialAccountType::PAYBILL->value);
    expect($accounts[$this->bank->ulid]['balance'])->toBe(700);
    expect($shown['total'])->toBe(4_500);
});

it('sums approved requisitions with no payout', function () {
    approvedRequisition(2_000);
    approvedRequisition(300);
    $paidOut = approvedRequisition(9_000);
    LedgerEntry::factory()
        ->payment()
        ->create(['financial_account_id' => $this->bank->id, 'requisition_id' => $paidOut->id, 'amount' => 9_000]);
    Requisition::factory()->create(['total_amount' => 400]);

    expect(shownBalances()['approved_not_paid_out'])->toBe(2_300);
});

it('counts an approval from before the cashbook once the treasurer says it is not paid yet', function () {
    $before = ['approved_at' => now()->subYear()];
    approvedRequisition(700)->update($before);
    approvedRequisition(500)->update([...$before, 'payout_confirmed_due_at' => now()]);

    expect(shownBalances()['approved_not_paid_out'])->toBe(500);
});

it('leaves out an inactive account', function () {
    $closed = FinancialAccount::factory()->create(['is_active' => false]);
    LedgerEntry::factory()->create(['financial_account_id' => $closed->id, 'amount' => 800]);

    $shown = shownBalances();

    expect(collect($shown['accounts'])->pluck('ulid'))->not->toContain($closed->ulid);
    expect($shown['total'])->toBe(0);
});

it('refuses a member', function () {
    actingAsTenantUser(['member'])->getJson(route('api.finance.balances'))->assertForbidden();
});
