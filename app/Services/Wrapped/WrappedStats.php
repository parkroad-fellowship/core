<?php

namespace App\Services\Wrapped;

use App\Models\Member;
use App\Services\Wrapped\Sections\BeyondSection;
use App\Services\Wrapped\Sections\FieldSection;
use App\Services\Wrapped\Sections\GrowthSection;
use App\Services\Wrapped\Sections\ImpactSection;
use App\Services\Wrapped\Sections\ReachSection;
use App\Services\Wrapped\Sections\TeamSection;

class WrappedStats
{
    public function __construct(
        private FieldSection $field,
        private ReachSection $reach,
        private ImpactSection $impact,
        private TeamSection $team,
        private BeyondSection $beyond,
        private GrowthSection $growth,
    ) {}

    /**
     * A null year means all time. Live figures include what is only true right now.
     */
    public function for(Member $member, ?int $year, bool $live = false): WrappedData
    {
        $current = [
            'field' => $this->field->compute($member, $year),
            'reach' => $this->reach->compute($member, $year),
            'impact' => $this->impact->compute($member, $year),
            'beyond' => $this->beyond->compute($member, $year),
        ];

        return new WrappedData(
            memberName: (string) $member->full_name,
            year: $year,
            computedAt: now()->toImmutable(),
            field: $current['field'],
            reach: $current['reach'],
            impact: $current['impact'],
            team: $this->team->compute($member, $year),
            beyond: $current['beyond'],
            growth: $this->growth->compute($member, $year, $current, $live),
        );
    }
}
