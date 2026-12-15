<?php

use App\Enums\PRFEntryType;
use App\Enums\PRFTransactionType;
use App\Models\AccountingEvent;
use App\Models\AllocationEntry;
use App\Models\ExpenseCategory;
use App\Models\LedgerEntry;
use App\Models\Member;

beforeEach(function () {
    $this->event = AccountingEvent::factory()->create();
    $this->missioner = Member::factory()->create();
});

/**
 * @return array<string, mixed>
 */
function cashFromPatron(AccountingEvent $event, Member $missioner): array
{
    return [
        'accounting_event_ulid' => $event->ulid,
        'member_ulid' => $missioner->ulid,
        'entry_type' => PRFEntryType::CREDIT->value,
        'unit_cost' => 3_500,
        'confirmation_message' => 'Cash',
        'narration' => 'From the school patron',
    ];
}

/**
 * @return array<string, mixed>
 */
function allocationEntryPayload(AccountingEvent $event, Member $member, PRFEntryType $type): array
{
    return [
        'accounting_event_ulid' => $event->ulid,
        'expense_category_ulid' => ExpenseCategory::factory()->create()->ulid,
        'member_ulid' => $member->ulid,
        'entry_type' => $type->value,
        'charge_type' => PRFTransactionType::cases()[0]->value,
        'charge' => 0,
        'unit_cost' => 100,
        'quantity' => 1,
        'confirmation_message' => 'TA45ZSLTTX',
        'narration' => 'Fuel',
    ];
}

it('refuses a member recording money received', function () {
    $member = actingAsTenantUser(['member']);

    $member
        ->postJson(route('api.allocation-entries.add-token'), cashFromPatron($this->event, $this->missioner))
        ->assertForbidden();
    $member
        ->postJson(
            route('api.allocation-entries.store'),
            allocationEntryPayload($this->event, $this->missioner, PRFEntryType::CREDIT),
        )
        ->assertForbidden();

    expect(AllocationEntry::query()->count())->toBe(0);
});

it('refuses a member turning an expense into money received', function () {
    $expense = AllocationEntry::factory()->for($this->event)->debit(100)->create();

    actingAsTenantUser(['member'])->putJson(
        route('api.allocation-entries.update', $expense->ulid),
        allocationEntryPayload($this->event, $this->missioner, PRFEntryType::CREDIT),
    )->assertForbidden();

    expect($expense->fresh()->entry_type)->toBe(PRFEntryType::DEBIT);
});

it('lets the treasurer record cash a patron gave a missioner, in no account', function () {
    actingAsTenantUser(['treasurer'])->postJson(
        route('api.allocation-entries.add-token'),
        cashFromPatron($this->event, $this->missioner),
    )->assertSuccessful();

    $received = AllocationEntry::query()->where('accounting_event_id', $this->event->id)->sole();

    expect($received->is_token_of_appreciation)->toBeTrue();
    expect($received->member_id)->toBe($this->missioner->id);
    expect((int) $received->amount)->toBe(3_500);
    expect(LedgerEntry::query()->where('accounting_event_id', $this->event->id)->count())->toBe(0);
});

it('requires the mission and the member', function () {
    actingAsTenantUser(['treasurer'])
        ->postJson(route('api.allocation-entries.add-token'), [
            ...cashFromPatron($this->event, $this->missioner),
            'accounting_event_ulid' => null,
            'member_ulid' => null,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['accounting_event_ulid', 'member_ulid']);
});

it('still lets a member record an expense', function () {
    actingAsTenantUser(['member'])->postJson(
        route('api.allocation-entries.store'),
        allocationEntryPayload($this->event, $this->missioner, PRFEntryType::DEBIT),
    )->assertSuccessful();

    expect(AllocationEntry::query()->sole()->entry_type)->toBe(PRFEntryType::DEBIT);
});

it('still lets a member edit an expense', function () {
    $expense = AllocationEntry::factory()->for($this->event)->debit(100)->create();

    actingAsTenantUser(['member'])->putJson(
        route('api.allocation-entries.update', $expense->ulid),
        allocationEntryPayload($this->event, $this->missioner, PRFEntryType::DEBIT),
    )->assertSuccessful();
});

it('refuses a desk secretary deleting money received but not an expense', function () {
    $credit = AllocationEntry::factory()->for($this->event)->credit(500)->create();
    $expense = AllocationEntry::factory()->for($this->event)->debit(100)->create();
    $secretary = actingAsTenantUser(['organising secretary']);

    $secretary->deleteJson(route('api.allocation-entries.destroy', $credit->ulid))->assertForbidden();
    $secretary->deleteJson(route('api.allocation-entries.destroy', $expense->ulid))->assertNoContent();

    expect($credit->fresh()->trashed())->toBeFalse();
});

it('takes only a credit as money received', function () {
    actingAsTenantUser(['treasurer'])
        ->postJson(route('api.allocation-entries.add-token'), [
            ...cashFromPatron($this->event, $this->missioner),
            'entry_type' => PRFEntryType::DEBIT->value,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['entry_type']);
});
