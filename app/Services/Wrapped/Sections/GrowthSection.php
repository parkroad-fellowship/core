<?php

namespace App\Services\Wrapped\Sections;

use App\Enums\PRFMissionStatus;
use App\Models\Member;
use App\Models\Mission;
use App\Services\Wrapped\MemberMissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * How the year compares with the member's own past, and what is next.
 */
class GrowthSection
{
    public function __construct(
        private FieldSection $field,
        private ReachSection $reach,
        private ImpactSection $impact,
    ) {}

    /**
     * @param  array{
     *     field: array<string, mixed>,
     *     reach: array<string, mixed>,
     *     impact: array<string, mixed>,
     *     beyond: array<string, mixed>,
     * }  $current
     * @return array{
     *     previous_year: array{missions_count: int, days_on_field: int, schools_count: int, decisions_total: int}|null,
     *     changes: array{missions_count: int, days_on_field: int, schools_count: int, decisions_total: int}|null,
     *     badges: list<array{key: string, name: string, description: string}>,
     *     lifetime: array{missions_count: int, schools_count: int, decisions_total: int, first_year: ?int},
     *     upcoming_missions_count: ?int,
     * }
     */
    public function compute(Member $member, ?int $year, array $current, bool $live): array
    {
        $previous = $year === null ? null : $this->figures($member, $year - 1);

        return [
            'previous_year' => $previous,
            'changes' => $this->changes($current, $previous),
            'badges' => $this->badges($member, $year, $current),
            'lifetime' => $this->lifetime($member),
            'upcoming_missions_count' => $live ? $this->upcomingMissions($member) : null,
        ];
    }

    /**
     * @return array{missions_count: int, days_on_field: int, schools_count: int, decisions_total: int}
     */
    private function figures(Member $member, int $year): array
    {
        $field = $this->field->compute($member, $year);

        return [
            'missions_count' => $field['missions_count'],
            'days_on_field' => $field['days_on_field'],
            'schools_count' => $this->reach->compute($member, $year)['schools_count'],
            'decisions_total' => $this->impact->compute($member, $year)['decisions_total'],
        ];
    }

    /**
     * @param  array{field: array<string, mixed>, reach: array<string, mixed>, impact: array<string, mixed>}  $current
     * @param  array{missions_count: int, days_on_field: int, schools_count: int, decisions_total: int}|null  $previous
     * @return array{missions_count: int, days_on_field: int, schools_count: int, decisions_total: int}|null
     */
    private function changes(array $current, ?array $previous): ?array
    {
        if ($previous === null || $previous['missions_count'] === 0) {
            return null;
        }

        return [
            'missions_count' => $this->figure($current, 'field.missions_count') - $previous['missions_count'],
            'days_on_field' => $this->figure($current, 'field.days_on_field') - $previous['days_on_field'],
            'schools_count' => $this->figure($current, 'reach.schools_count') - $previous['schools_count'],
            'decisions_total' => $this->figure($current, 'impact.decisions_total') - $previous['decisions_total'],
        ];
    }

    /**
     * @param  array<string, mixed>  $current
     * @return list<array{key: string, name: string, description: string}>
     */
    private function badges(Member $member, ?int $year, array $current): array
    {
        /** @var array<string, array{string, int}> $definitions */
        $definitions = config('prf.wrapped.badges');

        $badges = [];

        foreach ($definitions as $key => [$path, $threshold]) {
            if ($this->figure($current, $path) >= $threshold) {
                $badges[] = $this->badge($key, $threshold);
            }
        }

        if (
            $year !== null
            && $this->figure($current, 'field.missions_count') > 0
            && MemberMissions::before($member, $year)->doesntExist()
        ) {
            $badges[] = [
                'key' => 'first_year',
                'name' => 'First year on the field',
                'description' => 'First year on the field',
            ];
        }

        return $badges;
    }

    /**
     * @return array{key: string, name: string, description: string}
     */
    private function badge(string $key, int $threshold): array
    {
        [$name, $description] = match ($key) {
            'mission_veteran' => ['Mission Veteran', "Served on {$threshold}+ missions"],
            'harvest_partner' => ['Harvest Partner', "Served on missions where {$threshold}+ students made a decision"],
            'school_explorer' => ['School Explorer', "Served at {$threshold}+ different schools"],
            'faithful_servant' => ['Faithful Servant', "Served in {$threshold}+ months in a row"],
            'learning_champion' => ['Learning Champion', "Completed {$threshold}+ courses"],
            'prayer_warrior' => ['Prayer Warrior', "Responded to {$threshold}+ prayer prompts"],
            default => throw new InvalidArgumentException("No badge is defined for [{$key}]."),
        };

        return ['key' => $key, 'name' => $name, 'description' => $description];
    }

    /**
     * @param  array<string, mixed>  $current
     */
    private function figure(array $current, string $path): int
    {
        $value = data_get($current, $path);

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @return array{missions_count: int, schools_count: int, decisions_total: int, first_year: ?int}
     */
    private function lifetime(Member $member): array
    {
        $firstStart = MemberMissions::for($member)->min('start_date');

        return [
            'missions_count' => MemberMissions::for($member)->count(),
            'schools_count' => $this->reach->compute($member, null)['schools_count'],
            'decisions_total' => $this->impact->compute($member, null)['decisions_total'],
            'first_year' => is_string($firstStart) ? Carbon::parse($firstStart)->year : null,
        ];
    }

    /** Approved missions still to come that the member has no subscription to. */
    private function upcomingMissions(Member $member): int
    {
        return Mission::query()
            ->upcoming()
            ->where('status', PRFMissionStatus::APPROVED)
            ->whereDoesntHave('missionSubscriptions', function (Builder $subscriptions) use ($member): void {
                $subscriptions->where('member_id', $member->id);
            })
            ->count();
    }
}
