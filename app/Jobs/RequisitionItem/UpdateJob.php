<?php

namespace App\Jobs\RequisitionItem;

use App\Enums\PRFRequisitionItemKind;
use App\Exceptions\ChargeItemExists;
use App\Jobs\Concerns\RefusesStaleEdits;
use App\Jobs\Concerns\ResolvesULIDs;
use App\Models\ExpenseCategory;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdateJob
{
    use Dispatchable;
    use RefusesStaleEdits;
    use ResolvesULIDs;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
        public string $ulid,
    ) {}

    public function handle(): RequisitionItem
    {
        $requisitionItem = RequisitionItem::query()->where('ulid', $this->ulid)->firstOrFail();

        $attributes = $this->resolveULIDs(Arr::except($this->data, ['base', 'own']), [
            'requisition_ulid' => Requisition::class,
            'expense_category_ulid' => ExpenseCategory::class,
        ]);

        return DB::transaction(function () use ($requisitionItem, $attributes): RequisitionItem {
            // A locking read: the row cannot move to another requisition before this commits.
            $requisitionItem = RequisitionItem::query()
                ->whereKey($requisitionItem->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Moving it changes both requisitions.
            Requisition::lockForChange(
                $requisitionItem->requisition_id,
                $attributes['requisition_id'] ?? $requisitionItem->requisition_id,
            );

            $targetId = $attributes['requisition_id'] ?? $requisitionItem->requisition_id;

            throw_if(
                $targetId !== $requisitionItem->requisition_id
                && $requisitionItem->kind === PRFRequisitionItemKind::TRANSACTION_CHARGE
                && RequisitionItem::hasChargeItem($targetId),
                ChargeItemExists::class,
            );

            $this->refuseStaleEdit($this->data, [
                'expense_category_ulid' => $requisitionItem->expenseCategory?->ulid,
                'item_name' => $requisitionItem->item_name,
                'narration' => $requisitionItem->narration,
                'unit_price' => $requisitionItem->unit_price,
                'quantity' => $requisitionItem->quantity,
            ]);

            $requisitionItem->update($attributes);

            return $requisitionItem;
        });
    }
}
