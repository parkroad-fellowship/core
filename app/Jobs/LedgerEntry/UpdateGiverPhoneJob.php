<?php

namespace App\Jobs\LedgerEntry;

use App\Models\LedgerEntry;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * The number to thank the giver on. It is how to reach them, not money, so it can be set on lines
 * posted from elsewhere too. The member's own record is left as it is.
 */
class UpdateGiverPhoneJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
        public string $phone,
    ) {}

    public function handle(): LedgerEntry
    {
        $entry = LedgerEntry::query()->where('ulid', $this->ulid)->whereNotNull('receipt_number')->firstOrFail();

        $entry->update(['giver_phone' => $this->phone]);

        return $entry;
    }
}
