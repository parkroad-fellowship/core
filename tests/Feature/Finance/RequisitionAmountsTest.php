<?php

use App\Enums\PRFPaymentMethod;
use App\Exports\Requisition\Export;
use App\Jobs\PaymentInstruction\CreateJob as CreatePaymentInstructionJob;
use App\Jobs\RequisitionItem\CreateJob as CreateItemJob;
use App\Models\ExpenseCategory;
use App\Models\PaymentInstruction;
use App\Models\Requisition;
use App\Models\RequisitionItem;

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
