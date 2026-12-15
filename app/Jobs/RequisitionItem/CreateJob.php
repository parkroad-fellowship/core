<?php

namespace App\Jobs\RequisitionItem;

use App\Enums\PRFRequisitionItemKind;
use App\Exceptions\ChargeItemExists;
use App\Models\ExpenseCategory;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CreateJob
{
    use Dispatchable;

    public function __construct(
        public array $data,
    ) {}

    public function handle(): RequisitionItem
    {
        $data = $this->data;

        $requisition = Requisition::where('ulid', $data['requisition_ulid'])->firstOrFail();
        $data['requisition_id'] = $requisition->id;
        Arr::forget($data, 'requisition_ulid');

        $expenseCategory = ExpenseCategory::where('ulid', $data['expense_category_ulid'])->firstOrFail();
        $data['expense_category_id'] = $expenseCategory->id;
        Arr::forget($data, 'expense_category_ulid');

        $totalPrice = $data['unit_price'] * $data['quantity'];
        $data['total_price'] = $totalPrice;

        $data['kind'] = PRFRequisitionItemKind::from((int) ($data['kind'] ?? PRFRequisitionItemKind::NORMAL->value));

        return DB::transaction(function () use ($data): RequisitionItem {
            Requisition::lockForChange($data['requisition_id']);

            // Checked under the lock, so two requests cannot both add one.
            throw_if(
                $data['kind'] === PRFRequisitionItemKind::TRANSACTION_CHARGE
                && RequisitionItem::hasChargeItem($data['requisition_id']),
                ChargeItemExists::class,
            );

            return RequisitionItem::create($data);
        });
    }
}
