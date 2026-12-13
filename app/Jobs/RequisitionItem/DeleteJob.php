<?php

namespace App\Jobs\RequisitionItem;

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
            Requisition::lockForChange($requisitionItem->requisition_id);

            $requisitionItem->delete();
        });
    }
}
