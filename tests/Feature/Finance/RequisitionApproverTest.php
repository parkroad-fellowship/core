<?php

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFFinancialAccountType;
use App\Enums\PRFPaymentMethod;
use App\Events\Requisition\RequisitionApproved;
use App\Events\Requisition\RequisitionPaidOut;
use App\Events\Requisition\RequisitionRejected;
use App\Events\Requisition\RequisitionReviewRequested;
use App\Jobs\PaymentInstruction\CreateJob as CreatePaymentInstructionJob;
use App\Jobs\Requisition\RejectJob;
use App\Jobs\Requisition\RequestReviewJob;
use App\Jobs\RequisitionItem\CreateJob as CreateItemJob;
use App\Models\AllocationEntry;
use App\Models\ExpenseCategory;
use App\Models\LedgerEntry;
use App\Models\Member;
use App\Models\Requisition;
use App\Models\User;
use App\Services\Finance\ChartOfAccounts;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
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
