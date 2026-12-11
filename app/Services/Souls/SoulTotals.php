<?php

namespace App\Services\Souls;

use App\Enums\PRFMissionStatus;
use App\Models\Mission;
use App\Models\Soul;
use App\Models\SoulTally;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reads souls and tallies from the database. Every reported soul figure comes from here.
 */
class SoulTotals
{
    /** One mission, whatever its status. */
    public static function forMission(Mission $mission): SoulSummary
    {
        return self::forMissions(Mission::withTrashed()->whereKey($mission->getKey()));
    }

    /**
     * Exactly the missions the caller's query selects.
     *
     * @param  Builder<Mission>  $missions
     */
    public static function forMissions(Builder $missions): SoulSummary
    {
        return SoulSummary::fromRows(self::rows($missions));
    }

    /**
     * Keyed by mission id; missions with nothing recorded are absent.
     *
     * @param  Builder<Mission>  $missions
     * @return Collection<int, SoulSummary>
     */
    public static function perMission(Builder $missions): Collection
    {
        return self::rows($missions)
            ->groupBy('mission_id')
            ->map(fn(Collection $rows): SoulSummary => SoulSummary::fromRows($rows));
    }

    /** The figure across missions: serviced missions only, dated by their start date. */
    public static function forServiced(?CarbonInterface $from = null, ?CarbonInterface $to = null): SoulSummary
    {
        $missions = Mission::query()->where('status', PRFMissionStatus::SERVICED);

        if ($from !== null) {
            $missions->whereDate('start_date', '>=', $from);
        }

        if ($to !== null) {
            $missions->whereDate('start_date', '<=', $to);
        }

        return self::forMissions($missions);
    }

    /**
     * Named and keyed in figures per mission and decision type. The union arms start from the
     * models so that the tenant and soft delete scopes apply to both; raw selects are needed
     * for the aggregates.
     *
     * @param  Builder<Mission>  $missions
     * @return Collection<int, array{mission_id: int, decision_type: int, named: int, tally: int}>
     */
    private static function rows(Builder $missions): Collection
    {
        $missionIds = (clone $missions)->select('missions.id');

        $named = Soul::query()
            ->select(['mission_id', 'decision_type'])
            ->selectRaw('count(*) as named, 0 as tally')
            ->groupBy('mission_id', 'decision_type')
            ->toBase();

        // select() has to replace, not append: it drops the model's withCount column, which would break the union.
        $tallies = SoulTally::query()
            ->select(['mission_id', 'decision_type'])
            ->selectRaw('0 as named')
            ->addSelect('count as tally')
            ->toBase();

        return $named
            ->newQuery()
            ->fromSub($named->unionAll($tallies), 'soul_counts')
            ->select(['mission_id', 'decision_type'])
            ->selectRaw('sum(named) as named, sum(tally) as tally')
            ->whereIn('mission_id', $missionIds)
            ->groupBy('mission_id', 'decision_type')
            ->get()
            ->map(function (object $row): array {
                /** @var object{mission_id: int|string, decision_type: int|string, named: int|string, tally: int|string} $row */
                return [
                    'mission_id' => (int) $row->mission_id,
                    'decision_type' => (int) $row->decision_type,
                    'named' => (int) $row->named,
                    'tally' => (int) $row->tally,
                ];
            })
            ->values();
    }
}
