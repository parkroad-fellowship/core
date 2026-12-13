<?php

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFFinancialAccountType;
use App\Events\Requisition\RequisitionApproved;
use App\Events\Requisition\RequisitionPaidOut;
use App\Events\Requisition\RequisitionRecalled;
use App\Models\LedgerEntry;
use App\Models\Member;
use App\Models\Requisition;
use App\Services\Finance\ChartOfAccounts;
use Illuminate\Support\Facades\Event;

function approvedRequisition(int $total = 6_000): Requisition
{
    return Requisition::factory()->create([
        'approval_status' => PRFApprovalStatus::APPROVED,
        'approved_at' => now(),
        'total_amount' => $total,
    ]);
}

beforeEach(function () {
    Event::fake([RequisitionApproved::class, RequisitionPaidOut::class, RequisitionRecalled::class]);

    $chart = app(ChartOfAccounts::class);
    $this->paybill = $chart->account(PRFFinancialAccountType::PAYBILL);
    $this->bank = $chart->account(PRFFinancialAccountType::BANK);
    $this->requisition = approvedRequisition();
    $this->url = route('api.requisitions.record-disbursement', $this->requisition->ulid);
});

it('records the payout from the account chosen', function () {
    actingAsTenantUser()->postJson($this->url, [
        'financial_account_ulid' => $this->bank->ulid,
        'charge' => 78,
        'reference' => 'QX1',
    ])->assertOk()->assertJsonPath('data.paid_out_at', today()->toDateString())->assertJsonPath('data.paid_out_from', $this->bank->name);

    expect($this->bank->fresh()->balance)->toBe(-6_078);
    Event::assertDispatchedTimes(RequisitionPaidOut::class, 1);
});

it('refuses a second payout', function () {
    $client = actingAsTenantUser();
    $client->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid])->assertOk();

    $client->postJson($this->url, [
        'financial_account_ulid' => $this->paybill->ulid,
    ])->assertUnprocessable()->assertJsonPath('code', 'already_paid_out');

    expect(LedgerEntry::query()->where('requisition_id', $this->requisition->id)->count())->toBe(1);
    Event::assertDispatchedTimes(RequisitionPaidOut::class, 1);
});

it('uses the account entered when an old deleted line was on another account', function () {
    $client = actingAsTenantUser();
    $client->postJson($this->url, ['financial_account_ulid' => $this->paybill->ulid])->assertOk();
    LedgerEntry::query()->where('requisition_id', $this->requisition->id)->sole()->delete();

    $client->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid])->assertOk();

    expect(LedgerEntry::withTrashed()->where('requisition_id', $this->requisition->id)->sole())
        ->financial_account_id->toBe($this->bank->id)
        ->deleted_at->toBeNull();
    Event::assertDispatchedTimes(RequisitionPaidOut::class, 1);
});

it('removes the payout from the cashbook when the requisition is recalled', function () {
    $client = actingAsTenantUser();
    Member::factory()->create(['user_id' => auth()->id()]);
    $client->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid, 'charge' => 78])->assertOk();

    $client->postJson(route('api.requisitions.recall', $this->requisition->ulid), [
        'approval_notes' => 'Wrong amount',
    ])->assertOk();

    expect(LedgerEntry::query()->where('requisition_id', $this->requisition->id)->count())
        ->toBe(0)
        ->and($this->bank->fresh()->balance)
        ->toBe(0);
});

it('refuses a future paid-on date', function () {
    actingAsTenantUser()->postJson($this->url, [
        'financial_account_ulid' => $this->bank->ulid,
        'paid_on' => today()->addDay()->toDateString(),
    ])->assertUnprocessable()->assertJsonValidationErrors('paid_on');
});

it('refuses an approver without cashbook rights naming an account', function () {
    $requisition = Requisition::factory()->create(['total_amount' => 6_000]);
    $client = actingAsTenantUser(['chairperson', 'member']);
    $approver = Member::factory()->create(['user_id' => auth()->id()]);
    $requisition->update(['appointed_approver_id' => $approver->id]);

    $client->postJson(route('api.requisitions.approve', $requisition->ulid), [
        'expected_total' => 6_000,
        'financial_account_ulid' => $this->bank->ulid,
    ])->assertUnprocessable()->assertJsonValidationErrors('financial_account_ulid');

    expect($requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::PENDING);
});

it('lists approved requisitions with no payout', function () {
    $paid = approvedRequisition();
    Requisition::factory()->create(['total_amount' => 500]);
    $client = actingAsTenantUser();
    $client->postJson(route('api.requisitions.record-disbursement', $paid->ulid), [
        'financial_account_ulid' => $this->bank->ulid,
    ])->assertOk();

    $client
        ->getJson(route('api.requisitions.index', ['filter' => ['awaiting_payout' => 1]]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $this->requisition->ulid)
        ->assertJsonPath('data.0.paid_out_at', null)
        ->assertJsonPath('meta.awaiting_payout_count', 1);
});

it('sends the paid-out event again when a recalled requisition is re-approved and paid', function () {
    $client = actingAsTenantUser();
    $approver = Member::factory()->create(['user_id' => auth()->id()]);
    $this->requisition->update(['appointed_approver_id' => $approver->id]);
    $client->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid])->assertOk();
    $client->postJson(route('api.requisitions.recall', $this->requisition->ulid), [
        'approval_notes' => 'Check it',
    ])->assertOk();
    $this->travel(1)->minutes();
    $client->postJson(route('api.requisitions.approve', $this->requisition->ulid), [
        'expected_total' => 6_000,
    ])->assertOk();

    $client->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid])->assertOk();

    Event::assertDispatchedTimes(RequisitionPaidOut::class, 2);
});

it('refuses to recall a paid-out requisition without cashbook rights', function () {
    LedgerEntry::factory()->create(['requisition_id' => $this->requisition->id]);
    $client = actingAsTenantUser(['chairperson', 'member']);
    Member::factory()->create(['user_id' => auth()->id()]);

    $client->postJson(route('api.requisitions.recall', $this->requisition->ulid), [
        'approval_notes' => 'Wrong',
    ])->assertUnprocessable()->assertJsonPath('code', 'paid_out');

    expect($this->requisition->fresh()->approval_status)
        ->toBe(PRFApprovalStatus::APPROVED)
        ->and(LedgerEntry::query()->where('requisition_id', $this->requisition->id)->count())
        ->toBe(1);
});

it('recalls an unpaid requisition without cashbook rights', function () {
    $client = actingAsTenantUser(['chairperson', 'member']);
    Member::factory()->create(['user_id' => auth()->id()]);

    $client->postJson(route('api.requisitions.recall', $this->requisition->ulid), [
        'approval_notes' => 'Wrong',
    ])->assertOk();

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::RECALLED);
});

it('refuses to approve with an account while an old payout line is still live', function () {
    $requisition = Requisition::factory()->create(['total_amount' => 6_000]);
    LedgerEntry::factory()->create([
        'requisition_id' => $requisition->id,
        'financial_account_id' => $this->paybill->id,
        'amount' => 1_000,
    ]);
    $client = actingAsTenantUser();
    $approver = Member::factory()->create(['user_id' => auth()->id()]);
    $requisition->update(['appointed_approver_id' => $approver->id]);

    $client->postJson(route('api.requisitions.approve', $requisition->ulid), [
        'expected_total' => 6_000,
        'financial_account_ulid' => $this->bank->ulid,
    ])->assertUnprocessable()->assertJsonPath('code', 'already_paid_out');

    expect($requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::PENDING);
});
