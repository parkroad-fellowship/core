<?php

namespace App\Jobs\SoulTally;

use App\Models\Mission;
use App\Models\SoulTally;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

/**
 * Brings a mission's tallies in line with the totals keyed in. An empty total removes the tally;
 * decision types that are not passed are left alone.
 */
class RecordJob
{
    use Dispatchable;

    /**
     * @param  array<int, int|null>  $counts  keyed by PRFSoulDecisionType value
     */
    public function __construct(
        public Mission $mission,
        public array $counts,
    ) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            $tallies = $this->mission
                ->soulTallies()
                ->get()
                ->keyBy(fn(SoulTally $tally): int => $tally->decision_type->value);

            foreach ($this->counts as $type => $count) {
                $tally = $tallies->get($type);

                if ($count === null || $count < 1) {
                    $tally?->delete();
                } elseif ($tally === null) {
                    CreateJob::dispatchSync([
                        'mission_ulid' => $this->mission->ulid,
                        'decision_type' => $type,
                        'count' => $count,
                    ]);
                } elseif ($tally->count !== $count) {
                    UpdateJob::dispatchSync(['count' => $count], $tally->ulid);
                }
            }
        });
    }
}
