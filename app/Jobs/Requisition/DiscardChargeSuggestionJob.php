<?php

namespace App\Jobs\Requisition;

use App\Models\Requisition;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

/**
 * "No thanks" to the suggested transaction charge. Kept on the requisition, so no phone asks again.
 */
class DiscardChargeSuggestionJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
    ) {}

    public function handle(): void
    {
        $requisition = Requisition::query()->where('ulid', $this->ulid)->firstOrFail();

        DB::transaction(function () use ($requisition): void {
            Requisition::lockForChange($requisition->id);

            $requisition->refresh();

            // The first answer's time stands.
            $requisition->update([
                'charge_suggestion_discarded_at' => $requisition->charge_suggestion_discarded_at ?? now(),
            ]);
        });
    }
}
