<?php

namespace App\Services\Wrapped\Sections;

use App\Models\Member;
use App\Models\School;
use App\Services\Wrapped\MemberMissions;
use Illuminate\Support\Collection;

/**
 * Where the member went. A soft deleted school is still counted by id but is not named,
 * and adds no students or kilometres.
 */
class ReachSection
{
    /**
     * @return array{
     *     schools_count: int,
     *     schools: list<array{ulid: string, name: string, missions_count: int}>,
     *     students_reached: int,
     *     new_schools_count: ?int,
     *     kilometres_travelled: ?int,
     * }
     */
    public function compute(Member $member, ?int $year): array
    {
        $missionsPerSchool = MemberMissions::for($member, $year)
            ->select('school_id')
            ->toBase()
            ->pluck('school_id')
            ->filter()
            ->countBy();

        $schools = School::query()->whereIn('id', $missionsPerSchool->keys())->orderBy('name')->get();

        $listed = $schools
            ->map(fn(School $school): array => [
                'ulid' => $school->ulid,
                'name' => $school->name,
                'missions_count' => $missionsPerSchool->get($school->id, 0),
            ])
            ->sortByDesc('missions_count')
            ->values()
            ->all();

        return [
            'schools_count' => $missionsPerSchool->count(),
            'schools' => array_values($listed),
            'students_reached' => (int) $schools->sum(fn(School $school): int => (int) $school->total_students),
            'new_schools_count' => $this->newSchools($member, $year, $missionsPerSchool->keys()),
            'kilometres_travelled' => $this->kilometresTravelled($schools, $missionsPerSchool),
        ];
    }

    /**
     * @param  Collection<int, int|string>  $schoolIds
     */
    private function newSchools(Member $member, ?int $year, Collection $schoolIds): ?int
    {
        if ($year === null) {
            return null;
        }

        $visitedBefore = MemberMissions::before($member, $year)
            ->whereIn('school_id', $schoolIds)
            ->distinct()
            ->count('school_id');

        return $schoolIds->count() - $visitedBefore;
    }

    /**
     * A round trip per mission, for the schools whose distance can be read.
     *
     * @param  Collection<int, School>  $schools
     * @param  Collection<array-key, int>  $missionsPerSchool
     */
    private function kilometresTravelled(Collection $schools, Collection $missionsPerSchool): ?int
    {
        $total = null;

        foreach ($schools as $school) {
            $distance = $this->kilometres($school->distance);

            if ($distance !== null) {
                $total = ($total ?? 0.0) + (2 * $distance * $missionsPerSchool->get($school->id, 0));
            }
        }

        return $total === null ? null : (int) round($total);
    }

    /** Reads Google's display text, such as "45.2 km", "1,204 km" or "850 m". */
    private function kilometres(?string $text): ?float
    {
        if (preg_match('/^([\d.,]+)\s*(km|m)\b/', $text ?? '', $matches) !== 1) {
            return null;
        }

        $number = str_replace(',', '', $matches[1]);

        if (!is_numeric($number)) {
            return null;
        }

        return $matches[2] === 'm' ? (float) $number / 1000 : (float) $number;
    }
}
