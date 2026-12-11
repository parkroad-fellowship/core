<?php

namespace App\Jobs\SoulTally;

use App\Jobs\Concerns\ResolvesULIDs;
use App\Models\Mission;
use App\Models\SoulTally;
use Illuminate\Foundation\Bus\Dispatchable;

class CreateJob
{
    use Dispatchable;
    use ResolvesULIDs;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
    ) {}

    public function handle(): SoulTally
    {
        return SoulTally::create($this->resolveULIDs($this->data, [
            'mission_ulid' => Mission::class,
        ]));
    }
}
