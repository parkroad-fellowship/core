<?php

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFEntryType;
use App\Enums\PRFPaymentMethod;
use App\Events\Requisition\RequisitionApproved;
use App\Exports\Requisition\Export;
use App\Jobs\PaymentInstruction\CreateJob as CreatePaymentInstructionJob;
use App\Jobs\Requisition\ApproveJob;
use App\Jobs\RequisitionItem\CreateJob as CreateItemJob;
use App\Models\AllocationEntry;
use App\Models\ExpenseCategory;
use App\Models\Member;
use App\Models\PaymentInstruction;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

function addItem(Requisition $requisition, int $unitPrice, int $quantity = 1): RequisitionItem
{
    return CreateItemJob::dispatchSync([
        'requisition_ulid' => $requisition->ulid,
        'expense_category_ulid' => ExpenseCategory::factory()->create()->ulid,
        'item_name' => 'Fuel',
        'unit_price' => $unitPrice,
        'quantity' => $quantity,
    ]);
}

function addPaymentInstruction(Requisition $requisition): PaymentInstruction
{
    return CreatePaymentInstructionJob::dispatchSync([
        'requisition_ulid' => $requisition->ulid,
        'payment_method' => PRFPaymentMethod::MPESA->value,
        'recipient_name' => 'Jane',
        'mpesa_phone_number' => 254712345678,
    ]);
}

function expectAmounts(Requisition $requisition, int $amount): void
{
    $requisition = $requisition->fresh();

    expect($requisition->total_amount)->toBe($amount);
    expect($requisition->paymentInstruction->amount)->toBe($amount);
}

function actingAsApprover(Requisition $requisition): void
{
    actingAsTenantUser();
    $approver = Member::factory()->create(['user_id' => auth()->id()]);
    $requisition->update(['appointed_approver_id' => $approver->id]);
    Event::fake([RequisitionApproved::class]);
}

function markApproved(Requisition $requisition): void
{
    $requisition->update(['approval_status' => PRFApprovalStatus::APPROVED]);
}

beforeEach(function () {
    $this->requisition = Requisition::factory()->create(['total_amount' => 0]);
});

it('updates the payment amount when an item is added after the payment details', function () {
    addItem($this->requisition, 45_000);
    addPaymentInstruction($this->requisition);
    addItem($this->requisition, 24_760);

    expectAmounts($this->requisition, 69_760);
});

it('re-sums the total when an item is edited', function () {
    $item = addItem($this->requisition, 3_250);
    addPaymentInstruction($this->requisition);

    actingAsTenantUser()->putJson(route('api.requisition-items.update', $item->ulid), [
        'unit_price' => 4_050,
    ])->assertOk();

    expectAmounts($this->requisition, 4_050);
});

it('re-sums when an item is deleted and when it is restored', function () {
    addItem($this->requisition, 1_000);
    $item = addItem($this->requisition, 500, 2);
    addPaymentInstruction($this->requisition);

    $item->delete();
    expectAmounts($this->requisition, 1_000);

    $item->restore();
    expectAmounts($this->requisition, 2_000);
});

it('re-sums both requisitions when an item is moved', function () {
    $other = Requisition::factory()->create(['total_amount' => 0]);
    addItem($this->requisition, 1_000);
    $item = addItem($this->requisition, 700);

    $item->update(['requisition_id' => $other->id]);

    expect($this->requisition->fresh()->total_amount)->toBe(1_000);
    expect($other->fresh()->total_amount)->toBe(700);
});

it('re-sums when an expense category is force deleted', function () {
    addItem($this->requisition, 1_000);
    $item = addItem($this->requisition, 700);
    addPaymentInstruction($this->requisition);

    $item->expenseCategory->forceDelete();

    expectAmounts($this->requisition, 1_000);
});

it('keeps the items of an expense category that spending still uses', function () {
    addItem($this->requisition, 1_000);
    $item = addItem($this->requisition, 700);
    AllocationEntry::factory()->debit(700, $item->expenseCategory)->create();

    expect(fn() => $item->expenseCategory->forceDelete())->toThrow(QueryException::class);

    expect(RequisitionItem::query()->whereKey($item->id)->exists())->toBeTrue();
    expect($this->requisition->fresh()->total_amount)->toBe(1_700);
});

it('takes the item total from unit price and quantity', function () {
    $item = addItem($this->requisition, 300, 3);

    $item->update(['total_price' => 1]);

    expect($item->fresh()->total_price)->toBe(900);
    expect($this->requisition->fresh()->total_amount)->toBe(900);
});

it('ignores total_amount sent on requisition update', function () {
    addItem($this->requisition, 4_050);

    actingAsTenantUser()->putJson(route('api.requisitions.update', $this->requisition->ulid), [
        'total_amount' => 3_250,
    ])->assertOk();

    expect($this->requisition->fresh()->total_amount)->toBe(4_050);
});

it('ignores an amount sent on payment instruction update', function () {
    addItem($this->requisition, 4_050);
    $paymentInstruction = addPaymentInstruction($this->requisition);

    actingAsTenantUser()->putJson(route('api.payment-instructions.update', $paymentInstruction->ulid), [
        'amount' => 3_250,
    ])->assertOk();

    expectAmounts($this->requisition, 4_050);
});

it('gives payment details saved without an amount the requisition total', function () {
    addItem($this->requisition, 4_050);

    // What the admin panel repeaters do: the amount field is not sent.
    $this->requisition
        ->paymentInstruction()
        ->create([
            'payment_method' => PRFPaymentMethod::MPESA->value,
            'recipient_name' => 'Jane',
        ]);

    expectAmounts($this->requisition, 4_050);
});

it('leaves a typed total alone when payment details are edited', function () {
    $requisition = Requisition::factory()->create(['total_amount' => 5_000]);
    $paymentInstruction = addPaymentInstruction($requisition);

    actingAsTenantUser()->putJson(route('api.payment-instructions.update', $paymentInstruction->ulid), [
        'recipient_name' => 'John',
    ])->assertOk();

    expectAmounts($requisition, 5_000);
});

it('updates an item when only the description is sent', function () {
    $item = addItem($this->requisition, 250, 4);

    actingAsTenantUser()->putJson(route('api.requisition-items.update', $item->ulid), [
        'narration' => 'Return trip',
    ])->assertOk();

    expect($item->fresh()->narration)->toBe('Return trip');
    expect($item->fresh()->total_price)->toBe(1_000);
});

it('prints the current total on the approval sheet', function () {
    addItem($this->requisition, 45_000);
    addPaymentInstruction($this->requisition);
    addItem($this->requisition, 24_760);

    $export = new Export($this->requisition->id);
    $rows = collect($export->map($export->query()->first()))->keyBy(0);

    expect($rows['Amount (KES):'][5])->toBe(69_760);
    expect($rows['Grand Total (KES):'][5])->toBe(69_760);
});

it('refuses a new item once approved', function () {
    $item = addItem($this->requisition, 1_000);
    markApproved($this->requisition);

    actingAsTenantUser()->postJson(route('api.requisition-items.store'), [
        'requisition_ulid' => $this->requisition->ulid,
        'expense_category_ulid' => $item->expenseCategory->ulid,
        'item_name' => 'Lunch',
        'unit_price' => 500,
        'quantity' => 1,
    ])->assertUnprocessable()->assertJsonPath('code', 'requisition_locked');

    actingAsTenantUser()->putJson(route('api.requisition-items.update', $item->ulid), [
        'unit_price' => 2_000,
    ])->assertUnprocessable()->assertJsonPath('code', 'requisition_locked');

    $this
        ->deleteJson(route('api.requisition-items.destroy', $item->ulid))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'requisition_locked');

    expect($this->requisition->requisitionItems()->count())->toBe(1);
    expect($this->requisition->fresh()->total_amount)->toBe(1_000);
});

it('refuses a payment change once approved', function () {
    addItem($this->requisition, 1_000);
    $paymentInstruction = addPaymentInstruction($this->requisition);
    markApproved($this->requisition);

    actingAsTenantUser()->postJson(route('api.payment-instructions.store'), [
        'requisition_ulid' => $this->requisition->ulid,
        'payment_method' => PRFPaymentMethod::MPESA->value,
        'recipient_name' => 'John',
    ])->assertUnprocessable()->assertJsonPath('code', 'requisition_locked');

    actingAsTenantUser()->putJson(route('api.payment-instructions.update', $paymentInstruction->ulid), [
        'recipient_name' => 'John',
    ])->assertUnprocessable()->assertJsonPath('code', 'requisition_locked');

    $this
        ->deleteJson(route('api.payment-instructions.destroy', $paymentInstruction->ulid))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'requisition_locked');

    expect($paymentInstruction->fresh()->recipient_name)->toBe('Jane');
    expect($paymentInstruction->fresh()->trashed())->toBeFalse();
});

it('refuses approval when the total has changed since it was shown', function () {
    actingAsApprover($this->requisition);
    addItem($this->requisition, 1_000);

    $this->postJson(route('api.requisitions.approve', $this->requisition->ulid), [
        'expected_total' => 900,
    ])->assertConflict()->assertJsonPath('code', 'total_changed')->assertJsonPath('total_amount', 1_000);

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::PENDING);
    expect(AllocationEntry::query()->where('requisition_id', $this->requisition->id)->count())->toBe(0);
});

it('approves when the total matches', function () {
    actingAsApprover($this->requisition);
    addItem($this->requisition, 1_000);

    $this->postJson(route('api.requisitions.approve', $this->requisition->ulid))->assertJsonValidationErrors(
        'expected_total',
    );

    $this->postJson(route('api.requisitions.approve', $this->requisition->ulid), [
        'expected_total' => 1_000,
    ])->assertOk();

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::APPROVED);
});

it('refuses approval of your own requisition', function () {
    actingAsApprover($this->requisition);
    addItem($this->requisition, 1_000);
    $this->requisition->update(['member_id' => Member::query()->where('user_id', auth()->id())->sole()->id]);

    $this->postJson(route('api.requisitions.approve', $this->requisition->ulid), [
        'expected_total' => 1_000,
    ])->assertUnprocessable()->assertJsonValidationErrors(['ulid' => 'You cannot approve your own requisition.']);

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::PENDING);
    expect(AllocationEntry::query()->where('requisition_id', $this->requisition->id)->count())->toBe(0);

    // Someone else can still approve it.
    actingAsApprover($this->requisition);

    $this->postJson(route('api.requisitions.approve', $this->requisition->ulid), [
        'expected_total' => 1_000,
    ])->assertOk();

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::APPROVED);
});

it('does not credit twice when approved twice', function () {
    actingAsApprover($this->requisition);
    addItem($this->requisition, 1_000);

    ApproveJob::dispatchSync($this->requisition->ulid, [], auth()->id());

    expect(fn() => ApproveJob::dispatchSync($this->requisition->ulid, [], auth()->id()))
        ->toThrow(ValidationException::class);
    expect(AllocationEntry::query()->where('requisition_id', $this->requisition->id)->count())->toBe(1);
});

it('refuses moving an item into an approved requisition', function () {
    $item = addItem($this->requisition, 1_000);
    $approved = Requisition::factory()->create(['total_amount' => 0]);
    markApproved($approved);

    actingAsTenantUser()->putJson(route('api.requisition-items.update', $item->ulid), [
        'requisition_ulid' => $approved->ulid,
    ])->assertUnprocessable()->assertJsonPath('code', 'requisition_locked');

    expect($item->fresh()->requisition_id)->toBe($this->requisition->id);
});

it('does not approve a requisition through an update', function () {
    actingAsTenantUser()->putJson(route('api.requisitions.update', $this->requisition->ulid), [
        'approval_status' => PRFApprovalStatus::APPROVED->value,
    ])->assertOk();

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::PENDING);
    expect(AllocationEntry::query()->where('requisition_id', $this->requisition->id)->count())->toBe(0);
});

it('does not reopen an approved requisition through an update', function () {
    markApproved($this->requisition);

    actingAsTenantUser()->putJson(route('api.requisitions.update', $this->requisition->ulid), [
        'approval_status' => PRFApprovalStatus::PENDING->value,
    ])->assertUnprocessable();

    expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::APPROVED);
});

describe('an edit made on an older copy', function () {
    beforeEach(function () {
        $this->requisition->update(['remarks' => 'Fare', 'requisition_date' => '2026-12-10']);
        $this->url = route('api.requisitions.update', $this->requisition->ulid);
        $this->base = ['remarks' => 'Fare', 'requisition_date' => '2026-12-10T00:00:00.000Z'];
    });

    it('refuses an edit of a requisition someone else has since edited', function () {
        $this->requisition->update(['remarks' => 'Fare and lunch']);

        actingAsTenantUser()->putJson($this->url, [
            'remarks' => 'Bus hire',
            'requisition_date' => '2026-12-10',
            'base' => $this->base,
        ])->assertConflict()->assertJsonPath('code', 'stale');

        expect($this->requisition->fresh()->remarks)->toBe('Fare and lunch');
    });

    it('takes an edit made on what the requisition holds, whatever moved its total', function () {
        $this->requisition->update(['total_amount' => 500]);

        actingAsTenantUser()->putJson($this->url, [
            'remarks' => 'Bus hire',
            'requisition_date' => '2026-12-11',
            'base' => $this->base,
        ])->assertOk();

        expect($this->requisition->fresh()->remarks)->toBe('Bus hire');
    });

    it('takes a second edit made while the first was still being sent', function () {
        $this->requisition->update(['remarks' => 'Bus hire']);

        actingAsTenantUser()->putJson($this->url, [
            'remarks' => 'Bus hire and lunch',
            'base' => ['remarks' => 'Fare'],
            'own' => ['remarks' => ['Bus hire']],
        ])->assertOk();

        expect($this->requisition->fresh()->remarks)->toBe('Bus hire and lunch');
    });

    it('refuses to edit a requisition once it has been sent', function () {
        $this->requisition->update(['approval_status' => PRFApprovalStatus::UNDER_REVIEW]);

        actingAsTenantUser()->putJson($this->url, ['remarks' => 'Bus hire'])->assertUnprocessable();

        expect($this->requisition->fresh()->remarks)->toBe('Fare');
    });

    it('refuses an edit of an item someone else has since edited', function () {
        $item = addItem($this->requisition, 1_000);
        $item->update(['unit_price' => 1_200]);

        actingAsTenantUser()
            ->putJson(route('api.requisition-items.update', $item->ulid), [
                'unit_price' => 900,
                'base' => ['unit_price' => 1_000],
            ])
            ->assertConflict()
            ->assertJsonPath('code', 'stale');

        expect(RequisitionItem::query()->find($item->id)->unit_price)->toBe(1_200);
    });
});

describe('the credit of a recalled requisition', function () {
    beforeEach(function () {
        actingAsApprover($this->requisition);
        addItem($this->requisition, 1_000);
        ApproveJob::dispatchSync($this->requisition->ulid, [], auth()->id());
        $this->recall = fn() => $this->postJson(route('api.requisitions.recall', $this->requisition->ulid), [
            'approval_notes' => 'Changed my mind',
        ]);
        $this->debits = fn() => (int) AllocationEntry::query()
            ->where('requisition_id', $this->requisition->id)
            ->where('entry_type', PRFEntryType::DEBIT)
            ->sum('amount');
    });

    it('is not reversed again by a second recall', function () {
        ($this->recall)()->assertOk();
        ($this->recall)()->assertUnprocessable();

        expect(($this->debits)())->toBe(1_000);
    });

    it('is not reversed again when recalled while under review once more', function () {
        ($this->recall)()->assertOk();
        $this->requisition->update(['approval_status' => PRFApprovalStatus::UNDER_REVIEW]);

        ($this->recall)()->assertOk();

        expect(($this->debits)())->toBe(1_000);
    });

    it('is reversed at the latest total after a second approval', function () {
        ($this->recall)()->assertOk();
        addItem($this->requisition->fresh(), 500);
        $this->requisition->update(['approval_status' => PRFApprovalStatus::UNDER_REVIEW]);
        ApproveJob::dispatchSync($this->requisition->ulid, [], auth()->id());

        ($this->recall)()->assertOk();

        expect(($this->debits)())->toBe(2_500);
    });

    it('can be edited by the requester again', function () {
        ($this->recall)()->assertOk();

        $this->putJson(route('api.requisitions.update', $this->requisition->ulid), [
            'remarks' => 'Bus hire and lunch',
        ])->assertOk();

        expect($this->requisition->fresh()->remarks)->toBe('Bus hire and lunch');
    });

    it('is not approved until it has been sent again', function () {
        ($this->recall)()->assertOk();

        expect(fn() => ApproveJob::dispatchSync($this->requisition->ulid, [], auth()->id()))
            ->toThrow(ValidationException::class);
        expect($this->requisition->fresh()->approval_status)->toBe(PRFApprovalStatus::RECALLED);
    });

    it('can be sent again to another approver by its requester', function () {
        ($this->recall)()->assertOk();
        $this->requisition->update(['member_id' => Member::query()->where('user_id', auth()->id())->value('id')]);
        addPaymentInstruction($this->requisition->fresh());
        $another = Member::factory()->create();

        $this->postJson(route('api.requisitions.request-review', $this->requisition->ulid), [
            'appointed_approver_ulid' => $another->ulid,
        ])->assertOk();

        expect($this->requisition->fresh())
            ->approval_status->toBe(PRFApprovalStatus::UNDER_REVIEW)
            ->appointed_approver_id->toBe($another->id);
    });
});
