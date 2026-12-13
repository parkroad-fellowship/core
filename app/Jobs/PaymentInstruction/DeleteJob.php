<?php

namespace App\Jobs\PaymentInstruction;

use App\Models\PaymentInstruction;
use App\Models\Requisition;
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
        $paymentInstruction = PaymentInstruction::query()->where('ulid', $this->ulid)->firstOrFail();

        DB::transaction(function () use ($paymentInstruction): void {
            // A locking read: the row cannot move to another requisition before this commits.
            $paymentInstruction = PaymentInstruction::query()
                ->whereKey($paymentInstruction->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            Requisition::lockForChange($paymentInstruction->requisition_id);

            $paymentInstruction->delete();
        });
    }
}
