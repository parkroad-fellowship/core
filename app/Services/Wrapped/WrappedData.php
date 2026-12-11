<?php

namespace App\Services\Wrapped;

use Carbon\CarbonImmutable;

/**
 * One member's Wrapped figures, as stored and as served.
 */
final readonly class WrappedData
{
    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $reach
     * @param  array<string, mixed>  $impact
     * @param  array<string, mixed>  $team
     * @param  array<string, mixed>  $beyond
     * @param  array<string, mixed>  $growth
     */
    public function __construct(
        public string $memberName,
        public ?int $year,
        public CarbonImmutable $computedAt,
        public array $field,
        public array $reach,
        public array $impact,
        public array $team,
        public array $beyond,
        public array $growth,
    ) {}

    /**
     * @return array{
     *     member_name: string,
     *     year: ?int,
     *     computed_at: string,
     *     field: array<string, mixed>,
     *     reach: array<string, mixed>,
     *     impact: array<string, mixed>,
     *     team: array<string, mixed>,
     *     beyond: array<string, mixed>,
     *     growth: array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        return [
            'member_name' => $this->memberName,
            'year' => $this->year,
            'computed_at' => $this->computedAt->toIso8601String(),
            'field' => $this->field,
            'reach' => $this->reach,
            'impact' => $this->impact,
            'team' => $this->team,
            'beyond' => $this->beyond,
            'growth' => $this->growth,
        ];
    }

    /**
     * @param  array<string, mixed>  $data  As produced by toArray().
     */
    public static function fromArray(array $data): self
    {
        /**
         * @var array{
         *     member_name: string,
         *     year: ?int,
         *     computed_at: string,
         *     field: array<string, mixed>,
         *     reach: array<string, mixed>,
         *     impact: array<string, mixed>,
         *     team: array<string, mixed>,
         *     beyond: array<string, mixed>,
         *     growth: array<string, mixed>,
         * } $data
         */
        return new self(
            memberName: $data['member_name'],
            year: $data['year'],
            computedAt: CarbonImmutable::parse($data['computed_at']),
            field: $data['field'],
            reach: $data['reach'],
            impact: $data['impact'],
            team: $data['team'],
            beyond: $data['beyond'],
            growth: $data['growth'],
        );
    }

    /**
     * The only figures the PDF, the public page and the AI context may see. The standout mission's
     * theme is free text that could name a person, so it is left out.
     *
     * @return array{
     *     member_name: string,
     *     year: ?int,
     *     computed_at: string,
     *     field: array<string, mixed>,
     *     reach: array<string, mixed>,
     *     impact: array<string, mixed>,
     *     growth: array{lifetime: mixed},
     * }
     */
    public function supporterSafe(): array
    {
        $impact = $this->impact;

        if (is_array($impact['standout_mission'] ?? null)) {
            unset($impact['standout_mission']['theme']);
        }

        return [
            'member_name' => $this->memberName,
            'year' => $this->year,
            'computed_at' => $this->computedAt->toIso8601String(),
            'field' => $this->field,
            'reach' => $this->reach,
            'impact' => $impact,
            'growth' => ['lifetime' => $this->growth['lifetime'] ?? null],
        ];
    }
}
