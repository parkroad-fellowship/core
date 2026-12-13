<?php

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFFinancialAccountType;
use App\Enums\PRFPaymentMethod;
use App\Events\Requisition\RequisitionPaidOut;
use App\Jobs\Requisition\ApproveJob;
use App\Jobs\Requisition\GenerateApprovalExportJob;
use App\Jobs\Requisition\RecordDisbursementJob;
use App\Jobs\Requisition\SendApprovalSMSJob;
use App\Jobs\SMS\SendSMSJob;
use App\Models\LedgerEntry;
use App\Models\Member;
use App\Models\PaymentInstruction;
use App\Models\Requisition;
use App\Notifications\Requisition\RequisitionApprovedNotification;
use App\Notifications\Requisition\RequisitionPaidOutNotification;
use App\Services\Finance\ChartOfAccounts;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TenantReferenceDataSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Maatwebsite\Excel\Facades\Excel;
use NotificationChannels\Fcm\FcmChannel;

beforeEach(function () {
    new RolesAndPermissionsSeeder()->run();
    new TenantReferenceDataSeeder()->run();

    Notification::fake();
    Bus::fake([SendSMSJob::class]);
    Excel::fake();

    $this->bank = app(ChartOfAccounts::class)->account(PRFFinancialAccountType::BANK);
    $this->approver = Member::factory()->create();
    $this->raiser = Member::factory()->create();
    $this->requisition = Requisition::factory()->create([
        'member_id' => $this->raiser->id,
        'appointed_approver_id' => $this->approver->id,
        'total_amount' => 6_000,
    ]);
    $this->title = $this->requisition->accountingEvent->name;
});

function paysTo(Requisition $requisition, ?int $phone): void
{
    PaymentInstruction::create([
        'requisition_id' => $requisition->id,
        'payment_method' => $phone === null ? PRFPaymentMethod::BANK_TRANSFER : PRFPaymentMethod::MPESA,
        'recipient_name' => 'Payee',
        'mpesa_phone_number' => $phone,
    ]);
}

function approve(array $data = []): void
{
    ApproveJob::dispatchSync(test()->requisition->ulid, $data, test()->approver->user_id);
}

function payOut(): void
{
    RecordDisbursementJob::dispatchSync(
        test()->requisition->ulid,
        ['financial_account_ulid' => test()->bank->ulid, 'reference' => 'QX1'],
        test()->approver->user_id,
    );
}

it('tells the member who raised it when approved', function () {
    approve();

    Notification::assertSentToTimes($this->raiser, RequisitionApprovedNotification::class, 1);
    Notification::assertSentToTimes($this->approver, RequisitionApprovedNotification::class, 1);
    Bus::assertNotDispatched(SendSMSJob::class);
});

it('tells a payee who is a member by push and stored notice', function () {
    configureIntegration(['firebase.service_account_json' => '{"type":"service_account"}']);
    $payee = Member::factory()->create(['phone_number' => '0712 345 678']);
    $payee->update(['fcm_tokens' => [['token' => 'payee-device', 'app' => 'missions_app']]]);
    paysTo($this->requisition, 712345678);

    approve();

    Notification::assertSentTo(
        $payee,
        RequisitionApprovedNotification::class,
        fn(RequisitionApprovedNotification $notification, array $channels) => (
            $notification->forPayee
            && in_array('database', $channels, true)
            && in_array(FcmChannel::class, $channels, true)
            && $payee->routeNotificationForFcm($notification) === ['payee-device']
        ),
    );
    Bus::assertNotDispatched(SendSMSJob::class);
});

it('texts a payee who is not a member', function () {
    paysTo($this->requisition, 722000111);

    approve();
    payOut();

    $amount = "KES 6,000 for \"{$this->title}\"";
    $date = today()->format('j M Y');

    Bus::assertDispatched(
        SendSMSJob::class,
        fn(SendSMSJob $job) => (
            $job->phoneNumber === '+254722000111'
            && $job->message === "PRF: {$amount} has been approved. You will get another message when it is paid out."
        ),
    );
    Bus::assertDispatched(
        SendSMSJob::class,
        fn(SendSMSJob $job) => $job->message === "PRF: {$amount} was paid out on {$date}. Code: QX1.",
    );
    Bus::assertDispatchedTimes(SendSMSJob::class, 2);
});

it('tells nobody extra when the payment has no phone', function () {
    paysTo($this->requisition, null);

    approve();
    payOut();

    Notification::assertSentTimes(RequisitionApprovedNotification::class, 2);
    Notification::assertSentTimes(RequisitionPaidOutNotification::class, 2);
    Bus::assertNotDispatched(SendSMSJob::class);
});

it('sends one notice when approved and paid together', function () {
    paysTo($this->requisition, 722000111);

    approve(['financial_account_ulid' => $this->bank->ulid]);

    Notification::assertNotSentTo($this->raiser, RequisitionApprovedNotification::class);
    Notification::assertSentToTimes($this->raiser, RequisitionPaidOutNotification::class, 1);
    Bus::assertDispatchedTimes(SendSMSJob::class, 1);
    Bus::assertDispatched(
        SendSMSJob::class,
        fn(SendSMSJob $job) => (
            $job->message
            === "PRF: KES 6,000 for \"{$this->title}\" has been approved and paid out on "
            . today()->format('j M Y')
            . '.'
        ),
    );
});

it('sends the paid-out notice once when the payout is recorded twice or restored', function () {
    approve();
    payOut();

    RequisitionPaidOut::dispatch($this->requisition->fresh());
    LedgerEntry::query()->where('requisition_id', $this->requisition->id)->sole()->delete();
    payOut();
    RequisitionPaidOut::dispatch($this->requisition->fresh());

    Notification::assertSentToTimes($this->raiser, RequisitionPaidOutNotification::class, 1);
});

/**
 * Approved, with the queued export job not run yet.
 */
function approvedWithoutNotice(): void
{
    test()->requisition->update([
        'approval_status' => PRFApprovalStatus::APPROVED,
        'approved_by' => test()->approver->id,
        'approved_at' => now(),
    ]);
}

it('does not promise a payout that was recorded before the approval notice went out', function () {
    paysTo($this->requisition, 722000111);
    approvedWithoutNotice();
    payOut();

    GenerateApprovalExportJob::dispatchSync($this->requisition->id);

    Notification::assertSentToTimes($this->raiser, RequisitionApprovedNotification::class, 1);
    Bus::assertDispatchedTimes(SendSMSJob::class, 1);
    Bus::assertDispatched(SendSMSJob::class, fn(SendSMSJob $job) => str_contains($job->message, 'was paid out on'));
});

it('does not announce an approval recalled before the notice went out', function () {
    paysTo($this->requisition, 722000111);
    approvedWithoutNotice();
    $this->requisition->update(['approval_status' => PRFApprovalStatus::PENDING]);

    GenerateApprovalExportJob::dispatchSync($this->requisition->id);

    Notification::assertNotSentTo($this->raiser, RequisitionApprovedNotification::class);
    Bus::assertNotDispatched(SendSMSJob::class);
    expect($this->requisition->fresh()->approval_notified_at)->toBeNull();
});

it('does not let an earlier approval claim a later approval\'s notice', function () {
    approvedWithoutNotice();

    GenerateApprovalExportJob::dispatchSync($this->requisition->id, approvedAt: now()->subDay()->toDateTimeString());

    Notification::assertNotSentTo($this->raiser, RequisitionApprovedNotification::class);
    expect($this->requisition->fresh()->approval_notified_at)->toBeNull();
});

it('announces the approval when the payout made with it was removed before the notice', function () {
    paysTo($this->requisition, 722000111);
    approvedWithoutNotice();
    payOut();
    LedgerEntry::query()->where('requisition_id', $this->requisition->id)->sole()->delete();
    $this->requisition->update(['paid_out_notified_at' => null]);
    Notification::fake();
    Bus::fake([SendSMSJob::class]);

    GenerateApprovalExportJob::dispatchSync($this->requisition->id, paidAtApproval: true);

    Notification::assertSentToTimes($this->raiser, RequisitionApprovedNotification::class, 1);
    Notification::assertNotSentTo($this->raiser, RequisitionPaidOutNotification::class);
    Bus::assertDispatched(SendSMSJob::class, fn(SendSMSJob $job) => str_contains($job->message, 'has been approved.'));
    expect($this->requisition->fresh()->paid_out_notified_at)->toBeNull();
});

it('names the amount that was paid out, not a later total', function () {
    approve();
    payOut();

    Notification::assertSentTo(
        $this->raiser,
        RequisitionPaidOutNotification::class,
        function (RequisitionPaidOutNotification $notification) {
            $this->requisition->total_amount = 7_000;
            $notification->requisition = $this->requisition;

            return (
                str_starts_with($notification->sentence(), 'KES 6,000')
                && str_starts_with($notification->forPayee()->sentence(), 'KES 6,000')
            );
        },
    );
});

it('drops the payee\'s approval notice once the requisition is paid out', function () {
    $payee = Member::factory()->create(['phone_number' => '0712 345 678']);
    paysTo($this->requisition, 712345678);
    approve();
    payOut();

    $notification = new RequisitionApprovedNotification($this->requisition, forPayee: true);

    expect($notification->shouldSend($payee, 'mail'))
        ->toBeFalse()
        ->and(new RequisitionApprovedNotification($this->requisition, 'approval.xlsx')->shouldSend($payee, 'mail'))
        ->toBeTrue();
});

it('does not repeat the approval notice when the job is retried', function () {
    paysTo($this->requisition, 722000111);
    approve();

    GenerateApprovalExportJob::dispatchSync($this->requisition->id);

    Notification::assertSentToTimes($this->raiser, RequisitionApprovedNotification::class, 1);
    Bus::assertDispatchedTimes(SendSMSJob::class, 1);
});

it('does not follow the combined notice with an approval notice when the job is retried', function () {
    paysTo($this->requisition, 722000111);
    approve(['financial_account_ulid' => $this->bank->ulid]);

    GenerateApprovalExportJob::dispatchSync($this->requisition->id, paidAtApproval: true);

    Notification::assertSentToTimes($this->raiser, RequisitionPaidOutNotification::class, 1);
    Notification::assertNotSentTo($this->raiser, RequisitionApprovedNotification::class);
    Bus::assertDispatchedTimes(SendSMSJob::class, 1);
});

it('still announces the approval when the payout notice went out first', function () {
    approvedWithoutNotice();
    payOut();

    GenerateApprovalExportJob::dispatchSync($this->requisition->id, paidAtApproval: true);

    Notification::assertSentToTimes($this->raiser, RequisitionPaidOutNotification::class, 1);
    Notification::assertSentToTimes($this->raiser, RequisitionApprovedNotification::class, 1);
});

it('drops the approval SMS when the requisition has moved on before it is sent', function (array $since) {
    $requisition = Requisition::factory()->create(['approval_status' => PRFApprovalStatus::APPROVED, ...$since]);

    app()->call([new SendApprovalSMSJob($requisition, '+254700000000', 'PRF: approved'), 'handle']);

    Bus::assertNotDispatched(SendSMSJob::class);
})->with([
    'paid out' => [['paid_outside_ledger_at' => '2026-03-01']],
    'recalled' => [['approval_status' => PRFApprovalStatus::PENDING]],
]);
