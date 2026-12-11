<?php

namespace App\Jobs\SoulTally;

use App\Models\SoulTally;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Arr;

/**
 * A tally keeps its mission and decision type; only the number and notes change.
 */
class UpdateJob
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
        public string $ulid,
    ) {}

    public function handle(): SoulTally
    {
        $tally = SoulTally::query()->where('ulid', $this->ulid)->firstOrFail();

        /** @var array<string, mixed> $attributes */
        $attributes = Arr::only($this->data, ['count', 'notes']);

        $tally->update($attributes);

        return $tally;
    }
}
