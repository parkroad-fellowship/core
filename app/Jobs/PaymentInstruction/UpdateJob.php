<?php

namespace App\Jobs\PaymentInstruction;

use App\Jobs\Concerns\ResolvesULIDs;
use App\Models\PaymentInstruction;
use App\Models\Requisition;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

class UpdateJob
{
    use Dispatchable;
    use ResolvesULIDs;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
        public string $ulid,
    ) {}

    public function handle(): PaymentInstruction
    {
        $paymentInstruction = PaymentInstruction::query()->where('ulid', $this->ulid)->firstOrFail();

        $attributes = $this->resolveULIDs($this->data, [
            'requisition_ulid' => Requisition::class,
        ]);

        return DB::transaction(function () use ($paymentInstruction, $attributes): PaymentInstruction {
            // A locking read: the row cannot move to another requisition before this commits.
            $paymentInstruction = PaymentInstruction::query()
                ->whereKey($paymentInstruction->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Moving it changes both requisitions.
            Requisition::lockForChange(
                $paymentInstruction->requisition_id,
                $attributes['requisition_id'] ?? $paymentInstruction->requisition_id,
            );

            $paymentInstruction->update($attributes);

            return $paymentInstruction;
        });
    }
}
