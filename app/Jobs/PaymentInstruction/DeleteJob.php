<?php

namespace App\Jobs\PaymentInstruction;

use App\Models\PaymentInstruction;
use App\Models\Requisition;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
    ) {}

    public function handle(): void
    {
        $paymentInstruction = PaymentInstruction::query()->where('ulid', $this->ulid)->firstOrFail();

        DB::transaction(function () use ($paymentInstruction): void {
            // Requisition before instruction, the order item changes take, so the two cannot deadlock.
            Requisition::lockForChange($paymentInstruction->requisition_id);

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

            $locked->delete();
        });
    }
}
