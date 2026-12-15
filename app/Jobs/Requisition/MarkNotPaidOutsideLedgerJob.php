<?php

namespace App\Jobs\Requisition;

use App\Models\Requisition;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MarkNotPaidOutsideLedgerJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
    ) {}

    /**
     * Takes the "paid before the cashbook" mark off, so the requisition awaits payout again. Later
     * imports leave it alone.
     *
     * @throws ValidationException
     */
    public function handle(): Requisition
    {
        return DB::transaction(function (): Requisition {
            $requisition = Requisition::query()->where('ulid', $this->ulid)->lockForUpdate()->firstOrFail();

            if ($requisition->paid_outside_ledger_at === null) {
                throw ValidationException::withMessages([
                    'ulid' => 'This requisition is not marked as paid before the cashbook.',
                ]);
            }

            $requisition->update([
                'paid_outside_ledger_at' => null,
                'payout_confirmed_due_at' => now(),
            ]);

            return $requisition;
        });
    }
}
