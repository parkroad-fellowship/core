<?php

namespace App\Jobs\PaymentInstruction;

use App\Jobs\Concerns\ResolvesULIDs;
use App\Models\PaymentInstruction;
use App\Models\Requisition;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
            // Requisitions before the instruction, the order item changes take, so the two cannot
            // deadlock. Moving it changes both requisitions.
            Requisition::lockForChange(
                $paymentInstruction->requisition_id,
                $attributes['requisition_id'] ?? $paymentInstruction->requisition_id,
            );

            $locked = PaymentInstruction::query()
                ->whereKey($paymentInstruction->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // It moved before the lock, so the requisition locked above is no longer its own.
            if ($locked->requisition_id !== $paymentInstruction->requisition_id) {
                throw ValidationException::withMessages([
                    'ulid' => 'These payment details moved to another requisition. Try again.',
                ]);
            }

            $locked->update($attributes);

            return $locked;
        });
    }
}
