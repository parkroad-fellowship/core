<?php

use App\Enums\PRFApprovalStatus;
use App\Enums\PRFRequisitionItemKind;
use App\Jobs\RequisitionItem\CreateJob as CreateItemJob;
use App\Models\ExpenseCategory;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Services\Finance\TransactionChargeSuggestion;
use Illuminate\Support\Str;

// Fees come from the rates TenantReferenceDataSeeder loads for Finance tests.

function chargeableItem(Requisition $requisition, int $unitPrice, int $quantity = 1): RequisitionItem
{
    return CreateItemJob::dispatchSync([
        'requisition_ulid' => $requisition->ulid,
        'expense_category_ulid' => ExpenseCategory::factory()->create()->ulid,
        'item_name' => 'Fuel',
        'unit_price' => $unitPrice,
        'quantity' => $quantity,
    ]);
}

function suggestedCharge(Requisition $requisition): ?int
{
    return new TransactionChargeSuggestion()->for($requisition->fresh());
}

function chargeSuggestionRoute(string $action, Requisition $requisition): string
{
    return route("api.requisitions.charge-suggestion.{$action}", $requisition->ulid);
}

function shownChargeSuggestion(Requisition $requisition): array
{
    return actingAsTenantUser()
        ->getJson(route('api.requisitions.show', [
            'ulid' => $requisition->ulid,
            'include' => 'requisitionItems',
        ]))
        ->assertOk()
        ->assertJsonStructure([
            'data' => ['charge_suggestion' => ['amount', 'item_ulid', 'item_amount', 'discarded_at']],
        ])
        ->json('data.charge_suggestion');
}

beforeEach(function () {
    $this->requisition = Requisition::factory()->create(['total_amount' => 0]);
});

it("suggests the sum of each item's fee", function () {
    chargeableItem($this->requisition, 4_500);
    chargeableItem($this->requisition, 2_500);

    expect(shownChargeSuggestion($this->requisition))->toBe([
        'amount' => 90,
        'item_ulid' => null,
        'item_amount' => null,
        'discarded_at' => null,
    ]);
});

it('counts an item once whatever its quantity', function () {
    chargeableItem($this->requisition, 150, 30);

    expect(suggestedCharge($this->requisition))->toBe(57);
});

it('adds nothing for an item above the highest band', function () {
    chargeableItem($this->requisition, 400_000);
    chargeableItem($this->requisition, 4_500);

    expect(suggestedCharge($this->requisition))->toBe(57);
});

it('suggests nothing when every item adds nothing', function () {
    chargeableItem($this->requisition, 400_000);

    expect(shownChargeSuggestion($this->requisition)['amount'])->toBeNull();
});

it('suggests nothing with no items', function () {
    expect(shownChargeSuggestion($this->requisition)['amount'])->toBeNull();
});

it('suggests nothing for a zero requisition', function () {
    chargeableItem($this->requisition, 4_500);
    $this->requisition->fresh()->update(['approval_status' => PRFApprovalStatus::GHOST]);

    expect(suggestedCharge($this->requisition))->toBeNull();
});

it('suggests nothing once approved', function () {
    chargeableItem($this->requisition, 4_500);
    $this->requisition->fresh()->update(['approval_status' => PRFApprovalStatus::APPROVED]);

    expect(shownChargeSuggestion($this->requisition)['amount'])->toBeNull();
});

it('suggests nothing while waiting for approval', function () {
    chargeableItem($this->requisition, 4_500);
    $this->requisition->fresh()->update(['approval_status' => PRFApprovalStatus::UNDER_REVIEW]);

    expect(shownChargeSuggestion($this->requisition)['amount'])->toBeNull();
});

it('accepting creates one charge item that counts towards the total', function () {
    chargeableItem($this->requisition, 4_500);
    chargeableItem($this->requisition, 2_500);
    $ulid = strtolower((string) Str::ulid());

    actingAsTenantUser()->postJson(chargeSuggestionRoute('accept', $this->requisition), [
        'ulid' => $ulid,
    ])->assertOk()->assertJsonPath('data.charge_suggestion.item_ulid', $ulid)->assertJsonPath('data.charge_suggestion.item_amount', 90)->assertJsonPath('data.total_amount', 7_090);

    $item = RequisitionItem::query()->where('ulid', $ulid)->firstOrFail();

    expect($item->kind)->toBe(PRFRequisitionItemKind::TRANSACTION_CHARGE);
    expect($item->expenseCategory->name)->toBe('Transaction Charges');
});

it('tells the apps each item\'s kind', function () {
    $item = chargeableItem($this->requisition, 4_500);
    $ulid = strtolower((string) Str::ulid());
    actingAsTenantUser()->postJson(chargeSuggestionRoute('accept', $this->requisition), ['ulid' => $ulid])->assertOk();

    actingAsTenantUser()
        ->getJson(route('api.requisition-items.show', $item->ulid))
        ->assertOk()
        ->assertJsonPath('data.kind', PRFRequisitionItemKind::NORMAL->value);
    actingAsTenantUser()
        ->getJson(route('api.requisition-items.show', $ulid))
        ->assertOk()
        ->assertJsonPath('data.kind', PRFRequisitionItemKind::TRANSACTION_CHARGE->value);
});

it('refuses a second charge item', function () {
    $item = chargeableItem($this->requisition, 4_500);

    actingAsTenantUser()->postJson(chargeSuggestionRoute('accept', $this->requisition))->assertOk();

    actingAsTenantUser()
        ->postJson(chargeSuggestionRoute('accept', $this->requisition))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'charge_item_exists');

    actingAsTenantUser()->postJson(route('api.requisition-items.store'), [
        'requisition_ulid' => $this->requisition->ulid,
        'expense_category_ulid' => $item->expenseCategory->ulid,
        'item_name' => 'Transaction Charges',
        'unit_price' => 57,
        'quantity' => 1,
        'kind' => PRFRequisitionItemKind::TRANSACTION_CHARGE->value,
    ])->assertUnprocessable()->assertJsonPath('code', 'charge_item_exists');

    expect($this->requisition->requisitionItems()->count())->toBe(2);
});

it('refuses to accept when there is nothing to suggest', function () {
    actingAsTenantUser()
        ->postJson(chargeSuggestionRoute('accept', $this->requisition))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'no_charge_suggestion');
});

it('refuses to answer the suggestion once approved', function (string $action) {
    chargeableItem($this->requisition, 4_500);
    $this->requisition->fresh()->update(['approval_status' => PRFApprovalStatus::APPROVED]);

    actingAsTenantUser()
        ->postJson(chargeSuggestionRoute($action, $this->requisition))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'requisition_locked');

    expect($this->requisition->requisitionItems()->count())->toBe(1);
    expect($this->requisition->fresh()->charge_suggestion_discarded_at)->toBeNull();
})->with(['accept', 'discard']);

it('discarding is remembered', function () {
    chargeableItem($this->requisition, 4_500);

    actingAsTenantUser()->postJson(chargeSuggestionRoute('discard', $this->requisition))->assertOk();

    expect($this->requisition->fresh()->charge_suggestion_discarded_at)->not->toBeNull();
    expect(shownChargeSuggestion($this->requisition)['discarded_at'])->not->toBeNull();
});

it('removing the charge item counts as discarding', function () {
    chargeableItem($this->requisition, 4_500);
    actingAsTenantUser()->postJson(chargeSuggestionRoute('accept', $this->requisition))->assertOk();
    $chargeItem = $this->requisition
        ->requisitionItems()
        ->where('kind', PRFRequisitionItemKind::TRANSACTION_CHARGE)
        ->firstOrFail();

    actingAsTenantUser()->deleteJson(route('api.requisition-items.destroy', $chargeItem->ulid))->assertNoContent();

    expect($this->requisition->fresh()->charge_suggestion_discarded_at)->not->toBeNull();
});

it('removing the charge item outside the API also counts as discarding', function () {
    chargeableItem($this->requisition, 4_500);
    actingAsTenantUser()->postJson(chargeSuggestionRoute('accept', $this->requisition))->assertOk();

    // As the admin panel's delete actions and repeaters do.
    $this->requisition
        ->requisitionItems()
        ->where('kind', PRFRequisitionItemKind::TRANSACTION_CHARGE)
        ->firstOrFail()
        ->delete();

    expect($this->requisition->fresh()->charge_suggestion_discarded_at)->not->toBeNull();
});

it('reports the new amount when items change after accepting', function () {
    chargeableItem($this->requisition, 4_500);
    chargeableItem($this->requisition, 2_500);
    actingAsTenantUser()->postJson(chargeSuggestionRoute('accept', $this->requisition))->assertOk();

    chargeableItem($this->requisition, 1_200);

    $shown = shownChargeSuggestion($this->requisition);

    expect($shown['amount'])->toBe(113);
    expect($shown['item_amount'])->toBe(90);
});

it('leaves the charge item out of its own sum', function () {
    chargeableItem($this->requisition, 4_500);
    actingAsTenantUser()->postJson(chargeSuggestionRoute('accept', $this->requisition))->assertOk();

    // Raised to an amount that would carry a fee of its own.
    $this->requisition
        ->requisitionItems()
        ->where('kind', PRFRequisitionItemKind::TRANSACTION_CHARGE)
        ->firstOrFail()
        ->update(['unit_price' => 600]);

    expect(suggestedCharge($this->requisition))->toBe(57);
});
