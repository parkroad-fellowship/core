<?php

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFFinancialAccountType;
use App\Enums\PRFProcessingStatus;
use App\Events\Requisition\RequisitionApproved;
use App\Events\Requisition\RequisitionPaidOut;
use App\Events\Requisition\RequisitionRecalled;
use App\Filament\Widgets\RequisitionsAwaitingDisbursementWidget;
use App\Jobs\Requisition\MarkNotPaidOutsideLedgerJob;
use App\Models\LedgerEntry;
use App\Models\LedgerImport;
use App\Models\Member;
use App\Models\Requisition;
use App\Services\Finance\ChartOfAccounts;
use App\Services\Finance\WorkbookImporter;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Activitylog\Models\Activity;

/**
 * Imports a one-line cashbook dated today.
 */
function importTodaysHistory(): array
{
    $book = new Spreadsheet();
    $sheet = $book->getActiveSheet()->setTitle('Paybill ' . today()->year);
    $sheet->fromArray(
        ['Date', 'Paid to', 'Description', 'Reference', 'Receipts', 'Payments', null, null, 'Desk/Category'],
        null,
        'A2',
    );
    $sheet->fromArray(
        [today()->format('d/m/Y'), 'Jane Giver', 'Gift', null, 100, null, null, null, 'Member Contribution'],
        null,
        'A4',
    );

    $path = tempnam(sys_get_temp_dir(), 'history') . '.xlsx';
    new Xlsx($book)->save($path);

    return app(WorkbookImporter::class)->import(LedgerImport::create([
        'file_path' => $path,
        'original_name' => 'cashbook.xlsx',
        'year' => today()->year,
        'status' => PRFProcessingStatus::PROCESSING,
    ]));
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
    // No notice was claimed (events are faked), so the new payout may still announce itself.
    Event::assertDispatchedTimes(RequisitionPaidOut::class, 2);
});

/**
 * Paid yesterday with a charge of 78 and reference QX1, then removed from the cashbook.
 */
function removedPayout(): void
{
    actingAsTenantUser()->postJson(test()->url, [
        'financial_account_ulid' => test()->bank->ulid,
        'charge' => 78,
        'reference' => 'QX1',
        'paid_on' => today()->subDay()->toDateString(),
    ])->assertOk();
    LedgerEntry::query()
        ->where('source_key', 'requisition:' . test()->requisition->id . ':disbursement')
        ->sole()
        ->delete();
}

it('restores a payout removed during this approval with its date and charge', function () {
    removedPayout();

    actingAsTenantUser()->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid])->assertOk();

    $payout = LedgerEntry::query()->where('source_key', "requisition:{$this->requisition->id}:disbursement")->sole();

    expect($payout->transacted_on->toDateString())
        ->toBe(today()->subDay()->toDateString())
        ->and($payout->reference)
        ->toBe('QX1')
        ->and($this->bank->fresh()->balance)
        ->toBe(-6_078);
});

it('prefills the panel form from the removed payout', function () {
    removedPayout();
    Filament::setCurrentPanel('admin');

    Livewire::test(RequisitionsAwaitingDisbursementWidget::class)->callAction(TestAction::make(
        'record_disbursement',
    )->table($this->requisition));

    $payout = LedgerEntry::query()->where('source_key', "requisition:{$this->requisition->id}:disbursement")->sole();

    expect($payout->transacted_on->toDateString())
        ->toBe(today()->subDay()->toDateString())
        ->and($payout->reference)
        ->toBe('QX1')
        ->and($this->bank->fresh()->balance)
        ->toBe(-6_078);
});

it('replaces a removed payout with the corrected values given', function () {
    removedPayout();

    actingAsTenantUser()->postJson($this->url, [
        'financial_account_ulid' => $this->bank->ulid,
        'charge' => 50,
        'reference' => 'QX2',
        'paid_on' => today()->toDateString(),
    ])->assertOk();

    $payout = LedgerEntry::withTrashed()
        ->where('source_key', "requisition:{$this->requisition->id}:disbursement")
        ->sole();

    expect($payout->transacted_on->toDateString())
        ->toBe(today()->toDateString())
        ->and($payout->reference)
        ->toBe('QX2')
        ->and($this->bank->fresh()->balance)
        ->toBe(-6_050);
});

it('keeps the date and charge of a removed payout when only the reference is corrected', function () {
    removedPayout();

    actingAsTenantUser()->postJson($this->url, [
        'financial_account_ulid' => $this->bank->ulid,
        'reference' => 'QX2',
    ])->assertOk();

    $payout = LedgerEntry::query()->where('source_key', "requisition:{$this->requisition->id}:disbursement")->sole();

    expect($payout->transacted_on->toDateString())
        ->toBe(today()->subDay()->toDateString())
        ->and($payout->reference)
        ->toBe('QX2')
        ->and($this->bank->fresh()->balance)
        ->toBe(-6_078);
});

it('announces a payout recorded again while its notice is unclaimed', function () {
    $client = actingAsTenantUser();
    $client->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid])->assertOk();
    LedgerEntry::query()->where('requisition_id', $this->requisition->id)->sole()->delete();
    $client->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid])->assertOk();

    $this->requisition->update(['paid_out_notified_at' => now()]);
    LedgerEntry::query()->where('requisition_id', $this->requisition->id)->sole()->delete();
    $client->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid])->assertOk();

    Event::assertDispatchedTimes(RequisitionPaidOut::class, 2);
});

it('refuses to recall once paid, even with cashbook rights, and leaves the lines', function () {
    $client = actingAsTenantUser();
    Member::factory()->create(['user_id' => auth()->id()]);
    $client->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid, 'charge' => 78])->assertOk();

    $client->postJson(route('api.requisitions.recall', $this->requisition->ulid), [
        'approval_notes' => 'Wrong amount',
    ])->assertUnprocessable()->assertJsonPath('code', 'paid_out');

    expect($this->requisition->fresh()->approval_status)
        ->toBe(PRFApprovalStatus::APPROVED)
        ->and($this->requisition->fresh()->canBeRecalled())
        ->toBeFalse()
        ->and(LedgerEntry::query()->where('requisition_id', $this->requisition->id)->count())
        ->toBe(2)
        ->and($this->bank->fresh()->balance)
        ->toBe(-6_078);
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

it('can be recalled after the treasurer removes a mistaken payout line', function () {
    $client = actingAsTenantUser();
    Member::factory()->create(['user_id' => auth()->id()]);
    $client->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid])->assertOk();
    $line = LedgerEntry::query()->where('requisition_id', $this->requisition->id)->sole();

    $client->deleteJson(route('api.ledger-entries.destroy', $line->ulid))->assertNoContent();
    $client->postJson(route('api.requisitions.recall', $this->requisition->ulid), [
        'approval_notes' => 'Changed my mind',
    ])->assertOk();

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::RECALLED);
});

it('refuses to recall a paid-out requisition', function () {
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

it('recalls an unpaid requisition', function () {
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

it('requisitions covered by an import are not awaiting payout', function () {
    $later = approvedRequisition();
    $later->update(['approved_at' => now()->addDay()]);
    $client = actingAsTenantUser();

    importTodaysHistory();

    expect($this->requisition->fresh()->paid_outside_ledger_at)
        ->not
        ->toBeNull()
        ->and($later->fresh()->paid_outside_ledger_at)
        ->toBeNull();

    $client
        ->getJson(route('api.requisitions.index', ['filter' => ['awaiting_payout' => 1]]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $later->ulid)
        ->assertJsonPath('meta.awaiting_payout_count', 1);
});

it('one can be marked as paid before the cashbook without posting a line', function () {
    Filament::setCurrentPanel('admin');
    actingAsTenantUser();

    Livewire::test(RequisitionsAwaitingDisbursementWidget::class)
        ->callAction(TestAction::make('paid_before_cashbook')->table($this->requisition))
        ->assertCanNotSeeTableRecords([$this->requisition]);

    expect($this->requisition->fresh()->paid_outside_ledger_at)
        ->not
        ->toBeNull()
        ->and(LedgerEntry::query()->count())
        ->toBe(0);
});

it('refuses to recall a requisition marked as paid', function () {
    $this->requisition->update(['paid_outside_ledger_at' => now()]);
    $client = actingAsTenantUser();
    Member::factory()->create(['user_id' => auth()->id()]);

    $client->postJson(route('api.requisitions.recall', $this->requisition->ulid), [
        'approval_notes' => 'Wrong',
    ])->assertUnprocessable()->assertJsonPath('code', 'paid_out');

    expect($this->requisition->fresh())
        ->approval_status->toBe(PRFApprovalStatus::APPROVED)
        ->paid_outside_ledger_at->not->toBeNull();
});

it('refuses to record a payout on a requisition marked as paid', function () {
    $this->requisition->update(['paid_outside_ledger_at' => now()]);

    actingAsTenantUser()->postJson($this->url, [
        'financial_account_ulid' => $this->bank->ulid,
    ])->assertUnprocessable()->assertJsonPath('code', 'paid_outside_ledger');

    expect(LedgerEntry::query()->count())->toBe(0);
});

it('can be unmarked, paid, and is not marked again by an import', function () {
    $this->requisition->update(['paid_outside_ledger_at' => now()]);
    $client = actingAsTenantUser();

    MarkNotPaidOutsideLedgerJob::dispatchSync($this->requisition->ulid);

    $summary = importTodaysHistory();

    expect($summary['marked_paid'])->toBe([])->and($this->requisition->fresh()->paid_outside_ledger_at)->toBeNull();

    $client->postJson($this->url, ['financial_account_ulid' => $this->bank->ulid])->assertOk();
});

it('lists and logs what an import marked as paid', function () {
    actingAsTenantUser();

    $summary = importTodaysHistory();

    expect($summary['marked_paid'])
        ->toBe([$this->requisition->ulid])
        ->and(Activity::query()->where('description', 'Marked as paid before the cashbook by an import')->count())
        ->toBe(1);
});
