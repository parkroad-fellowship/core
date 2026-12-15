<?php

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFFinancialAccountType;
use App\Enums\PRFPaymentMethod;
use App\Enums\PRFResponsibleDesk;
use App\Events\Requisition\RequisitionApproved;
use App\Events\Requisition\RequisitionPaidOut;
use App\Events\Requisition\RequisitionRejected;
use App\Events\Requisition\RequisitionReviewRequested;
use App\Filament\Resources\AccountingEvents\Pages\EditAccountingEvent;
use App\Filament\Resources\AccountingEvents\RelationManagers\RequisitionsRelationManager as EventRequisitions;
use App\Filament\Resources\Missions\Pages\EditMission;
use App\Filament\Resources\Missions\RelationManagers\RequisitionsRelationManager as MissionRequisitions;
use App\Filament\Resources\Requisitions\RequisitionResource;
use App\Jobs\PaymentInstruction\CreateJob as CreatePaymentInstructionJob;
use App\Jobs\Requisition\ApproveJob;
use App\Jobs\Requisition\RejectJob;
use App\Jobs\Requisition\RequestReviewJob;
use App\Jobs\RequisitionItem\CreateJob as CreateItemJob;
use App\Models\AllocationEntry;
use App\Models\ExpenseCategory;
use App\Models\LedgerEntry;
use App\Models\Member;
use App\Models\Mission;
use App\Models\Requisition;
use App\Models\User;
use App\Services\Finance\ChartOfAccounts;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * @param  list<string>  $roles
 * @return array{0: User, 1: Member}
 */
function userWithMember(array $roles = ['super admin', 'member']): array
{
    $user = tenantUser(createOrGetTenant(), $roles);

    return [$user, Member::factory()->create(['user_id' => $user->id])];
}

function signedInAs(User $user): TestCase
{
    return test()->actingAs($user)->withHeaders(tenantHeaders(createOrGetTenant()));
}

function approveRequisition(User $user, Requisition $requisition)
{
    return signedInAs($user)->postJson(route('api.requisitions.approve', $requisition->ulid), [
        'expected_total' => 1_000,
    ]);
}

function requestReviewFrom(User $user, Requisition $requisition, Member $approver)
{
    return signedInAs($user)->postJson(route('api.requisitions.request-review', $requisition->ulid), [
        'appointed_approver_ulid' => $approver->ulid,
    ]);
}

function rejectRequisition(User $user, Requisition $requisition)
{
    return signedInAs($user)->postJson(route('api.requisitions.reject', $requisition->ulid), [
        'approval_notes' => 'Over budget',
    ]);
}

beforeEach(function () {
    // Without the edit permission: a requester needs none to pick their approver.
    [$this->requester, $this->requesterMember] = userWithMember(['member']);
    [$this->approver, $this->approverMember] = userWithMember();
    [$this->other, $this->otherMember] = userWithMember();

    $this->requisition = Requisition::factory()->create([
        'member_id' => $this->requesterMember->id,
        'total_amount' => 0,
    ]);
    CreateItemJob::dispatchSync([
        'requisition_ulid' => $this->requisition->ulid,
        'expense_category_ulid' => ExpenseCategory::factory()->create()->ulid,
        'item_name' => 'Fuel',
        'unit_price' => 1_000,
        'quantity' => 1,
    ]);
    CreatePaymentInstructionJob::dispatchSync([
        'requisition_ulid' => $this->requisition->ulid,
        'payment_method' => PRFPaymentMethod::MPESA->value,
        'recipient_name' => 'Jane',
        'mpesa_phone_number' => 254712345678,
    ]);

    Event::fake([
        RequisitionApproved::class,
        RequisitionPaidOut::class,
        RequisitionRejected::class,
        RequisitionReviewRequested::class,
    ]);
});

it('refuses approval by someone who is not the appointed approver', function () {
    $this->requisition->update(['appointed_approver_id' => $this->approverMember->id]);

    approveRequisition($this->other, $this->requisition)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ulid' => 'Only the appointed approver can approve this requisition.']);

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::PENDING);
    expect(AllocationEntry::query()->where('requisition_id', $this->requisition->id)->count())->toBe(0);
});

it('refuses approval when no approver is appointed', function () {
    approveRequisition($this->approver, $this->requisition)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ulid' => 'Only the appointed approver can approve this requisition.']);

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::PENDING);
});

it('refuses approval by a user with no member record', function () {
    $user = tenantUser(createOrGetTenant());

    approveRequisition($user, $this->requisition)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ulid' => 'Only the appointed approver can approve this requisition.']);
});

it('lets the appointed approver approve', function () {
    $this->requisition->update(['appointed_approver_id' => $this->approverMember->id]);

    approveRequisition($this->approver, $this->requisition)->assertOk();

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::APPROVED);
});

it('lets the requester change the approver', function () {
    requestReviewFrom($this->requester, $this->requisition, $this->approverMember)->assertOk();
    requestReviewFrom($this->requester, $this->requisition, $this->otherMember)->assertOk();

    expect($this->requisition->fresh()->appointed_approver_id)->toBe($this->otherMember->id);
    Event::assertDispatchedTimes(RequisitionReviewRequested::class, 2);

    approveRequisition($this->approver, $this->requisition)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ulid' => 'Only the appointed approver can approve this requisition.']);
    approveRequisition($this->other, $this->requisition)->assertOk();
});

it('lets an editor appoint and remind, but not change the approver', function () {
    requestReviewFrom($this->other, $this->requisition, $this->approverMember)->assertOk();
    requestReviewFrom($this->other, $this->requisition, $this->approverMember)->assertOk();

    requestReviewFrom($this->other, $this->requisition, $this->otherMember)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'appointed_approver_ulid' => 'Only the requester can change the appointed approver.',
        ]);

    expect($this->requisition->fresh()->appointed_approver_id)->toBe($this->approverMember->id);
    Event::assertDispatchedTimes(RequisitionReviewRequested::class, 2);
});

it('refuses the requester as approver', function () {
    requestReviewFrom($this->requester, $this->requisition, $this->requesterMember)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'appointed_approver_ulid' => 'The requester cannot be the appointed approver.',
        ]);

    expect($this->requisition->fresh()->appointed_approver_id)->toBeNull();
    Event::assertNotDispatched(RequisitionReviewRequested::class);
});

it('refuses another review of an approved requisition', function () {
    $this->requisition->update([
        'appointed_approver_id' => $this->approverMember->id,
        'approval_status' => PRFApprovalStatus::APPROVED,
    ]);

    requestReviewFrom($this->requester, $this->requisition, $this->otherMember)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('ulid');

    expect($this->requisition->fresh())
        ->approval_status->toBe(PRFApprovalStatus::APPROVED)
        ->appointed_approver_id->toBe($this->approverMember->id);
    Event::assertNotDispatched(RequisitionReviewRequested::class);
});

it('answers an unknown requisition without a server error', function () {
    $requisition = new Requisition()->forceFill(['ulid' => '01jzzzzzzzzzzzzzzzzzzzzzzz']);

    requestReviewFrom($this->other, $requisition, $this->approverMember)->assertUnprocessable();
});

it('refuses an editor who appoints themselves', function () {
    requestReviewFrom($this->other, $this->requisition, $this->otherMember)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'appointed_approver_ulid' => 'You cannot appoint yourself as the approver.',
        ]);

    expect($this->requisition->fresh()->appointed_approver_id)->toBeNull();
    Event::assertNotDispatched(RequisitionReviewRequested::class);
});

it('lets the appointed approver send themselves a reminder', function () {
    $this->requisition->update(['appointed_approver_id' => $this->approverMember->id]);

    requestReviewFrom($this->approver, $this->requisition, $this->approverMember)->assertOk();

    expect($this->requisition->fresh()->appointed_approver_id)->toBe($this->approverMember->id);
    Event::assertDispatchedTimes(RequisitionReviewRequested::class, 1);
});

it('refuses self-appointment in the job when the approver changed after validation', function () {
    $this->requisition->update(['appointed_approver_id' => $this->otherMember->id]);

    expect(fn() => RequestReviewJob::dispatchSync(
        $this->requisition->ulid,
        ['appointed_approver_ulid' => $this->approverMember->ulid],
        $this->approver->id,
    ))
        ->toThrow(ValidationException::class, 'You cannot appoint yourself as the approver.');

    expect($this->requisition->fresh()->appointed_approver_id)->toBe($this->otherMember->id);
});

it('keeps the requester\'s newer approver when a stale reminder lands in the job', function () {
    $this->requisition->update(['appointed_approver_id' => $this->otherMember->id]);

    expect(fn() => RequestReviewJob::dispatchSync(
        $this->requisition->ulid,
        ['appointed_approver_ulid' => $this->approverMember->ulid],
        $this->other->id,
    ))
        ->toThrow(ValidationException::class, 'Only the requester can change the appointed approver.');

    expect($this->requisition->fresh()->appointed_approver_id)->toBe($this->otherMember->id);
    Event::assertNotDispatched(RequisitionReviewRequested::class);
});

it('refuses an approver change in the job without an actor', function () {
    $this->requisition->update(['appointed_approver_id' => $this->otherMember->id]);

    expect(fn() => RequestReviewJob::dispatchSync($this->requisition->ulid, [
        'appointed_approver_ulid' => $this->approverMember->ulid,
    ]))->toThrow(ValidationException::class, 'Only the requester can change the appointed approver.');

    expect($this->requisition->fresh()->appointed_approver_id)->toBe($this->otherMember->id);
});

it('lets the job remind the current approver without an actor', function () {
    $this->requisition->update(['appointed_approver_id' => $this->approverMember->id]);

    RequestReviewJob::dispatchSync($this->requisition->ulid, [
        'appointed_approver_ulid' => $this->approverMember->ulid,
    ]);

    expect($this->requisition->fresh())
        ->approval_status->toBe(PRFApprovalStatus::UNDER_REVIEW)
        ->appointed_approver_id->toBe($this->approverMember->id);
    Event::assertDispatchedTimes(RequisitionReviewRequested::class, 1);
});

it('refuses in the job an approval of a requisition rejected after validation', function () {
    $this->requisition->update([
        'appointed_approver_id' => $this->approverMember->id,
        'approval_status' => PRFApprovalStatus::REJECTED,
    ]);

    expect(fn() => ApproveJob::dispatchSync($this->requisition->ulid, ['expected_total' => 1_000], $this->approver->id))
        ->toThrow(ValidationException::class, 'You cannot approve an already rejected requisition.');

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::REJECTED);
    expect(AllocationEntry::query()->where('requisition_id', $this->requisition->id)->count())->toBe(0);
    Event::assertNotDispatched(RequisitionApproved::class);
});

it('lets the appointed approver reject without the reject permission', function () {
    [$chair, $chairMember] = userWithMember(['chairperson', 'member']);
    $this->requisition->update(['appointed_approver_id' => $chairMember->id]);

    rejectRequisition($chair, $this->requisition)->assertOk();

    expect($this->requisition->fresh())
        ->approval_status->toBe(PRFApprovalStatus::REJECTED)
        ->approved_by->toBe($chairMember->id);
    Event::assertDispatchedTimes(RequisitionRejected::class, 1);
});

it('refuses rejection by anyone else', function (array $roles, bool $appointed) {
    [$user, $member] = userWithMember($roles);
    $this->requisition->update([
        'appointed_approver_id' => $appointed ? $member->id : $this->approverMember->id,
    ]);

    rejectRequisition($user, $this->requisition)->assertForbidden();

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::PENDING);
    Event::assertNotDispatched(RequisitionRejected::class);
})->with([
    'another approver' => [['chairperson', 'member'], false],
    'appointed but cannot approve requisitions' => [['member'], true],
]);

it('lets a super admin reject without being appointed', function () {
    $this->requisition->update(['appointed_approver_id' => $this->approverMember->id]);

    rejectRequisition($this->other, $this->requisition)->assertOk();

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::REJECTED);
});

it('refuses to reject an approved requisition and keeps its cashbook lines', function () {
    $this->requisition->update(['appointed_approver_id' => $this->approverMember->id]);
    signedInAs($this->approver)->postJson(route('api.requisitions.approve', $this->requisition->ulid), [
        'expected_total' => 1_000,
        'financial_account_ulid' => app(ChartOfAccounts::class)->account(PRFFinancialAccountType::BANK)->ulid,
    ])->assertOk();
    $lines = LedgerEntry::query()->where('requisition_id', $this->requisition->id)->count();

    rejectRequisition($this->approver, $this->requisition)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ulid' => 'Recall this approved requisition before rejecting it.']);

    // The job refuses on its own too, for an approval that lands after validation.
    expect(fn() => RejectJob::dispatchSync(
        $this->requisition->ulid,
        ['approval_notes' => 'Over budget'],
        $this->approver->id,
    ))
        ->toThrow(ValidationException::class, 'Recall this approved requisition before rejecting it.');

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::APPROVED);
    expect($lines)->toBeGreaterThan(0);
    expect(LedgerEntry::query()->where('requisition_id', $this->requisition->id)->count())->toBe($lines);
    expect(AllocationEntry::query()->where('requisition_id', $this->requisition->id)->count())->toBe(1);
    Event::assertNotDispatched(RequisitionRejected::class);
});

it('refuses to reject a rejected requisition again', function () {
    $this->requisition->update([
        'appointed_approver_id' => $this->approverMember->id,
        'approval_status' => PRFApprovalStatus::REJECTED,
        'approval_notes' => 'First reason',
    ]);

    rejectRequisition($this->approver, $this->requisition)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ulid' => 'You cannot reject an already rejected requisition.']);

    expect($this->requisition->fresh())
        ->approval_status->toBe(PRFApprovalStatus::REJECTED)
        ->approval_notes->toBe('First reason');
    Event::assertNotDispatched(RequisitionRejected::class);
});

function panelAs(User $user): void
{
    Filament::setCurrentPanel('admin');
    test()->actingAs($user);
}

function eventRequisitions(Requisition $requisition)
{
    return Livewire::test(EventRequisitions::class, [
        'ownerRecord' => $requisition->accountingEvent,
        'pageClass' => EditAccountingEvent::class,
    ]);
}

it('saves a requisition that already names you as approver', function () {
    $this->requisition->update(['appointed_approver_id' => $this->otherMember->id]);
    panelAs($this->other);

    eventRequisitions($this->requisition)->callAction(TestAction::make('edit')->table($this->requisition), [
        'appointed_approver_id' => $this->otherMember->id,
    ])->assertHasNoFormErrors();

    expect($this->requisition->fresh()->appointed_approver_id)->toBe($this->otherMember->id);
});

it('refuses self-appointment in the accounting event requisitions', function () {
    panelAs($this->other);

    eventRequisitions($this->requisition)->callAction(TestAction::make('create')->table(), [
        'appointed_approver_id' => $this->otherMember->id,
    ])->assertHasFormErrors(['appointed_approver_id']);

    eventRequisitions($this->requisition)->callAction(TestAction::make('edit')->table($this->requisition), [
        'appointed_approver_id' => $this->otherMember->id,
    ])->assertHasFormErrors(['appointed_approver_id']);

    expect($this->requisition->fresh()->appointed_approver_id)->toBeNull();
});

it('refuses self-appointment in the mission requisitions', function () {
    panelAs($this->other);

    Livewire::test(MissionRequisitions::class, [
        'ownerRecord' => Mission::factory()->create(),
        'pageClass' => EditMission::class,
    ])
        ->callAction(TestAction::make('create')->table(), ['appointed_approver_id' => $this->otherMember->id])
        ->assertHasFormErrors(['appointed_approver_id']);
});

it('refuses yourself when assigning an approver in bulk', function () {
    panelAs($this->other);
    $messages = [];
    $fail = function (string $message) use (&$messages): void {
        $messages[] = $message;
    };

    // The list page is closed on the web, so the rule the bulk action uses is called directly.
    RequisitionResource::notYourself()('appointed_approver_id', (string) $this->approverMember->id, $fail);
    expect($messages)->toBe([]);

    RequisitionResource::notYourself()('appointed_approver_id', (string) $this->otherMember->id, $fail);
    expect($messages)->toBe(['You cannot appoint yourself as the approver.']);
});

it('shows the panel reject action only to those the API would let reject', function () {
    [$chair, $chairMember] = userWithMember(['chairperson', 'member']);
    [$plain, $plainMember] = userWithMember(['member']);
    $reject = TestAction::make('reject')->table($this->requisition);

    $this->requisition->update(['appointed_approver_id' => $chairMember->id]);
    panelAs($chair);
    eventRequisitions($this->requisition)->assertActionVisible($reject);

    // Holds the reject permission without being appointed.
    panelAs($this->other);
    eventRequisitions($this->requisition)->assertActionVisible($reject);

    // Appointed, but cannot approve requisitions.
    $this->requisition->update(['appointed_approver_id' => $plainMember->id]);
    panelAs($plain);
    eventRequisitions($this->requisition)->assertActionHidden($reject);
});

it('refuses in the job a rejector who is no longer the appointed approver', function () {
    [$chair, $chairMember] = userWithMember(['chairperson', 'member']);
    $this->requisition->update(['appointed_approver_id' => $this->approverMember->id]);

    expect(fn() => RejectJob::dispatchSync($this->requisition->ulid, ['approval_notes' => 'Over budget'], $chair->id))
        ->toThrow(ValidationException::class, 'Only the appointed approver can reject this requisition.');

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::PENDING);
    Event::assertNotDispatched(RequisitionRejected::class);
});

/**
 * What someone editing the page could send for the fields only the actions may set.
 *
 * @return array<string, mixed>
 */
function forgedOutcome(Member $member): array
{
    return [
        'approval_status' => PRFApprovalStatus::APPROVED->value,
        'approved_by' => $member->id,
        'approved_at' => now()->toDateTimeString(),
        'rejected_at' => now()->toDateTimeString(),
    ];
}

/**
 * @return array<string, mixed>
 */
function newRequisitionData(Member $requester, Member $approver): array
{
    return [
        'member_id' => $requester->id,
        'requisition_date' => now()->toDateString(),
        'responsible_desk' => PRFResponsibleDesk::MISSIONS_DESK->value,
        'appointed_approver_id' => $approver->id,
        'remarks' => 'Forged approval',
    ];
}

/**
 * @return array<string, mixed>
 */
function newRequisitionLines(): array
{
    return [
        'requisitionItems' => [[
            'expense_category_id' => ExpenseCategory::factory()->create()->id,
            'item_name' => 'Fuel',
            'unit_price' => 1_000,
            'quantity' => 1,
            'total_price' => 1_000,
        ]],
        'paymentInstruction' => [[
            'payment_method' => PRFPaymentMethod::MPESA->value,
            'recipient_name' => 'Jane',
        ]],
    ];
}

function expectNoOutcome(Requisition $requisition): void
{
    expect($requisition->fresh())
        ->approval_status->toBe(PRFApprovalStatus::PENDING)
        ->approved_by->toBeNull()
        ->approved_at->toBeNull()
        ->rejected_at->toBeNull();
}

it('ignores a forged approval in the accounting event requisitions', function () {
    Repeater::fake();
    $this->requisition->update(['appointed_approver_id' => $this->approverMember->id]);
    panelAs($this->other);
    $forged = forgedOutcome($this->otherMember);

    $create = eventRequisitions($this->requisition)
        ->mountAction(TestAction::make('create')->table())
        ->fillForm([
            ...newRequisitionData($this->requesterMember, $this->approverMember),
            ...newRequisitionLines(),
        ]);
    foreach ($forged as $field => $value) {
        $create->set("mountedActions.0.data.{$field}", $value);
    }
    $create->callMountedAction()->assertHasNoFormErrors();

    expectNoOutcome(Requisition::query()->where('remarks', 'Forged approval')->sole());

    $edit = eventRequisitions($this->requisition)->mountAction(TestAction::make('edit')->table($this->requisition));
    foreach ($forged as $field => $value) {
        $edit->set("mountedActions.0.data.{$field}", $value);
    }
    $edit->callMountedAction()->assertHasNoFormErrors();

    expectNoOutcome($this->requisition);
});

it('ignores a forged approval in the mission requisitions', function () {
    Repeater::fake();
    panelAs($this->other);

    $create = Livewire::test(MissionRequisitions::class, [
        'ownerRecord' => Mission::factory()->create(),
        'pageClass' => EditMission::class,
    ])
        ->mountAction(TestAction::make('create')->table())
        ->fillForm([
            ...newRequisitionData($this->requesterMember, $this->approverMember),
            ...newRequisitionLines(),
        ]);
    foreach (forgedOutcome($this->otherMember) as $field => $value) {
        $create->set("mountedActions.0.data.{$field}", $value);
    }
    $create->callMountedAction()->assertHasNoFormErrors();

    expectNoOutcome(Requisition::query()->where('remarks', 'Forged approval')->sole());
});
