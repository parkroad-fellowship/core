<?php

namespace App\Jobs\RequisitionItem;

use App\Enums\PRFRequisitionItemKind;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

class DeleteJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
    ) {}

    public function handle(): void
    {
        $requisitionItem = RequisitionItem::query()->where('ulid', $this->ulid)->firstOrFail();

        DB::transaction(function () use ($requisitionItem): void {
            // A locking read: the row cannot move to another requisition before this commits.
            $requisitionItem = RequisitionItem::query()
                ->whereKey($requisitionItem->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            Requisition::lockForChange($requisitionItem->requisition_id);

            $requisitionItem->delete();

            // Removing the suggested charge says no to it, so it is not offered again.
            if ($requisitionItem->kind === PRFRequisitionItemKind::TRANSACTION_CHARGE) {
                $requisitionItem->requisition?->update(['charge_suggestion_discarded_at' => now()]);
            }
        });
    }
}
