<?php

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFPaymentMethod;
use App\Models\AccountingEvent;
use App\Models\AppSetting;
use App\Models\ExpenseCategory;
use App\Models\Member;
use App\Models\Mission;
use App\Models\MissionFollowUpSend;
use App\Models\MissionOfflineMember;
use App\Models\PaymentInstruction;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Models\School;
use App\Notifications\Mission\MissionMorningDigestNotification;
use App\States\Mission\Approved;
use App\States\Mission\Cancelled;
use App\States\Mission\Pending;
use App\States\Mission\Postponed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

// 2026-12-15 is a Tuesday.

beforeEach(function () {
    Http::fake();
    Notification::fake();
    // Seeds the roles.
    actingAsTenantUser();
    AppSetting::set('desk_emails.missions', ['missions@example.org'], 'desk_emails', 'array');
    Carbon::setTestNow(Carbon::parse('2026-12-15 07:00', 'Africa/Nairobi'));
});

function digestSecretary(): Member
{
    $member = Member::factory()->create();
    $member->user->assignRole('missions secretary');

    return $member;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function missionOn(string $date, string $school = 'Kenya High', array $attributes = []): Mission
{
    return Mission::factory()->create([
        'school_id' => School::factory()->create(['name' => $school])->getKey(),
        'status' => Approved::class,
        'start_date' => $date,
        'end_date' => $date,
        'capacity' => null,
        ...$attributes,
    ]);
}

function requisitionFor(
    Mission $mission,
    PRFApprovalStatus $status = PRFApprovalStatus::PENDING,
    bool $entries = true,
    bool $recipient = false,
): Requisition {
    $event = AccountingEvent::query()
        ->where('accounting_eventable_id', $mission->id)
        ->first() ?? AccountingEvent::factory()->create(['accounting_eventable_id' => $mission->id]);
    $requisition = Requisition::factory()->create([
        'accounting_event_id' => $event->id,
        'approval_status' => $status,
    ]);

    if ($entries) {
        RequisitionItem::create([
            'requisition_id' => $requisition->id,
            'expense_category_id' => ExpenseCategory::factory()->create()->id,
            'item_name' => 'Transport',
            'unit_price' => 500,
            'quantity' => 1,
            'total_price' => 500,
        ]);
    }

    if ($recipient) {
        PaymentInstruction::create([
            'requisition_id' => $requisition->id,
            'payment_method' => PRFPaymentMethod::MPESA,
            'recipient_name' => 'Grace',
            'mpesa_phone_number' => 254700000000,
        ]);
    }

    return $requisition;
}

/**
 * @return list<string>
 */
function digestLines(Member $secretary): array
{
    test()->artisan('prf:missions:send-morning-digest')->assertSuccessful();

    return Notification::sent($secretary, MissionMorningDigestNotification::class)->first()?->lines ?? [];
}

it('asks for entries for missions within 14 days that have none', function () {
    $secretary = digestSecretary();
    missionOn('2026-12-29', 'Kenya High');
    requisitionFor(missionOn('2026-12-20', 'Alliance'), entries: false);
    requisitionFor(missionOn('2026-12-21', 'Mang\'u'), PRFApprovalStatus::REJECTED);
    missionOn('2026-12-30', 'Too Far');

    expect(digestLines($secretary))->toBe([
        'Alliance, Sun 20 Dec: fill in the requisition entries now',
        'Mang\'u, Mon 21 Dec: fill in the requisition entries now',
        'Kenya High, Tue 29 Dec: fill in the requisition entries now',
    ]);
});

it('leaves requisitions that were sent, approved or not needed alone', function (PRFApprovalStatus $status) {
    $secretary = digestSecretary();
    requisitionFor(missionOn('2026-12-16'), $status, recipient: true);

    expect(digestLines($secretary))->toBe([]);
    Notification::assertNotSentTo($secretary, MissionMorningDigestNotification::class);
    expect(MissionFollowUpSend::query()->count())->toBe(0);
})->with([PRFApprovalStatus::UNDER_REVIEW, PRFApprovalStatus::APPROVED, PRFApprovalStatus::GHOST]);

it('asks for an unsent requisition from three days before', function () {
    $secretary = digestSecretary();
    requisitionFor(missionOn('2026-12-18', 'Alliance'));
    requisitionFor(missionOn('2026-12-18', 'Mang\'u'), recipient: true);
    requisitionFor(missionOn('2026-12-19', 'Too Early'));

    expect(digestLines($secretary))->toBe([
        'Alliance, Fri 18 Dec: say who gets the money and ask for approval',
        'Mang\'u, Fri 18 Dec: ask for approval of the requisition',
    ]);
});

it('makes the day before stand out', function () {
    $secretary = digestSecretary();
    $mission = missionOn('2026-12-16');
    requisitionFor($mission);

    expect(digestLines($secretary))->toBe([
        'TOMORROW: Kenya High, Wed 16 Dec: say who gets the money and ask for approval',
    ]);
    Notification::assertSentTo(
        $secretary,
        MissionMorningDigestNotification::class,
        fn(MissionMorningDigestNotification $notification) => (
            str_starts_with($notification->title($secretary), 'Urgent')
            && $notification->target() === ['kind' => 'mission', 'ulids' => ['mission' => $mission->ulid]]
        ),
    );
});

it('lists missions short of missioners within 28 days, soonest first', function () {
    $secretary = digestSecretary();
    $later = missionOn('2027-01-12', 'Alliance', ['capacity' => 2]);
    $soon = missionOn('2027-01-02', 'Kenya High', ['capacity' => 4]);
    MissionOfflineMember::factory()->create(['mission_id' => $soon->id]);
    $full = missionOn('2027-01-03', 'Full', ['capacity' => 1]);
    MissionOfflineMember::factory()->create(['mission_id' => $full->id]);
    missionOn('2027-01-04', 'No Limit');
    missionOn('2027-01-13', 'Too Far', ['capacity' => 4]);

    expect(digestLines($secretary))->toBe([
        'Kenya High, Sat 2 Jan: 3 more needed',
        'Alliance, Tue 12 Jan: 2 more needed',
    ]);
    Notification::assertSentTo(
        $secretary,
        MissionMorningDigestNotification::class,
        fn(MissionMorningDigestNotification $notification) => $notification->target()['kind'] === 'missions',
    );
    expect($later->exists)->toBeTrue();
});

it('never lists missions that are cancelled, postponed or not approved', function (string $status) {
    $secretary = digestSecretary();
    missionOn('2026-12-16', 'Kenya High', ['status' => $status, 'capacity' => 4]);

    expect(digestLines($secretary))->toBe([]);
    Notification::assertNotSentTo($secretary, MissionMorningDigestNotification::class);
})->with([Cancelled::class, Postponed::class, Pending::class]);

it('sends one message a day, the push cut short and the email whole', function () {
    $secretary = digestSecretary();

    foreach (range(1, 7) as $day) {
        missionOn('2026-12-2' . $day, "School {$day}");
    }

    test()->artisan('prf:missions:send-morning-digest')->assertSuccessful();
    test()->artisan('prf:missions:send-morning-digest')->assertSuccessful();

    Notification::assertSentToTimes($secretary, MissionMorningDigestNotification::class, 1);
    Notification::assertSentOnDemandTimes(MissionMorningDigestNotification::class, 1);
    $notification = Notification::sent($secretary, MissionMorningDigestNotification::class)->first();
    // The command ended tenancy; the queued email is built inside it, and its link needs it.
    initTenancy(createOrGetTenant());

    expect($notification->body($secretary))
        ->toEndWith('and 2 more')
        ->and($notification->toMail($secretary)->introLines)
        ->toHaveCount(7);
});
