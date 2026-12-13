<?php

namespace App\Jobs\LedgerEntry;

use App\Exceptions\LedgerLineHasOwner;
use App\Models\LedgerEntry;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Removes a cashbook line on someone's request. Records that own lines delete theirs themselves.
 */
class DeleteJob
{
    use Dispatchable;

    public function __construct(
        public string $ulid,
    ) {}

    /**
     * @throws LedgerLineHasOwner
     */
    public function handle(): bool
    {
        $entry = LedgerEntry::query()->where('ulid', $this->ulid)->firstOrFail();

        throw_if($entry->hasOwner(), LedgerLineHasOwner::class);

        return (bool) $entry->delete();
    }
}
