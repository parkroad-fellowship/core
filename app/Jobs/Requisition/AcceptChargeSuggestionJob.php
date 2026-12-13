<?php

namespace App\Jobs\Requisition;

use App\Enums\PRFRequisitionItemKind;
use App\Exceptions\ChargeItemExists;
use App\Exceptions\NoChargeSuggestion;
use App\Jobs\RequisitionItem\CreateJob as CreateItemJob;
use App\Models\ExpenseCategory;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Services\Finance\TransactionChargeSuggestion;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

/**
 * Adds the suggested transaction charge as an item. From then on it is an ordinary item.
 */
class AcceptChargeSuggestionJob
{
    use Dispatchable;

    public const CATEGORY_NAME = 'Transaction Charges';

    /**
     * @param  array<string, mixed>  $data  Optionally the client-made `ulid` of the new item.
     */
    public function __construct(
        public string $ulid,
        public array $data = [],
    ) {}

    public function handle(TransactionChargeSuggestion $suggestion): RequisitionItem
    {
        $requisition = Requisition::query()->where('ulid', $this->ulid)->firstOrFail();

        return DB::transaction(function () use ($requisition, $suggestion): RequisitionItem {
            // Locked first, so the amount is worked out on items that cannot change meanwhile.
            Requisition::lockForChange($requisition->id);

            throw_if(RequisitionItem::hasChargeItem($requisition->id), ChargeItemExists::class);

            $requisition->refresh()->load('requisitionItems');

            $amount = $suggestion->for($requisition);

            throw_if($amount === null, NoChargeSuggestion::class);

            $category = ExpenseCategory::query()->firstOrCreate(['name' => self::CATEGORY_NAME], [
                'description' => 'M-Pesa / bank transfer costs incurred while disbursing mission funds',
            ]);

            $item = CreateItemJob::dispatchSync([
                ...$this->data,
                'requisition_ulid' => $requisition->ulid,
                'expense_category_ulid' => $category->ulid,
                'item_name' => self::CATEGORY_NAME,
                'unit_price' => $amount,
                'quantity' => 1,
                'kind' => PRFRequisitionItemKind::TRANSACTION_CHARGE->value,
            ]);

            // Accepting takes back an earlier "No thanks".
            $requisition->refresh()->update(['charge_suggestion_discarded_at' => null]);

            return $item;
        });
    }
}
