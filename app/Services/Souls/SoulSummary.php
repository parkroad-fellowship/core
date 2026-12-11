<?php

namespace App\Services\Souls;

use App\Enums\PRFSoulDecisionType;
use App\Models\Soul;
use App\Models\SoulTally;
use Illuminate\Support\Collection;

/**
 * Soul figures for one or many missions. A tally is the total keyed in for a decision type
 * and already includes the people recorded by name.
 */
final readonly class SoulSummary
{
    /**
     * @param  array<int, array{total: int, named: int}>  $byDecision  keyed by PRFSoulDecisionType value; types with nothing recorded are absent
     */
    public function __construct(
        public int $total,
        public int $named,
        public array $byDecision,
    ) {}

    /** The only copy of the counting rule: named people are part of the tally, never added to it. */
    public static function combine(int $tally, int $named): int
    {
        return max($tally, $named);
    }

    /**
     * Each row is one mission and decision type, so the rule is applied before anything is summed.
     *
     * @param  iterable<array{decision_type: int, named: int, tally: int}>  $rows
     */
    public static function fromRows(iterable $rows): self
    {
        $byDecision = [];
        $total = 0;
        $named = 0;

        foreach ($rows as $row) {
            $type = $row['decision_type'];
            $rowTotal = self::combine($row['tally'], $row['named']);

            $byDecision[$type] = [
                'total' => ($byDecision[$type]['total'] ?? 0) + $rowTotal,
                'named' => ($byDecision[$type]['named'] ?? 0) + $row['named'],
            ];

            $total += $rowTotal;
            $named += $row['named'];
        }

        ksort($byDecision);

        return new self($total, $named, $byDecision);
    }

    /**
     * One mission's already loaded souls and tallies.
     *
     * @param  Collection<int, Soul>  $souls
     * @param  Collection<int, SoulTally>  $tallies
     */
    public static function fromLoaded(Collection $souls, Collection $tallies): self
    {
        $rows = [];

        foreach ($souls as $soul) {
            // The column is not null and defaults to Salvation.
            $type = $soul->decision_type->value ?? PRFSoulDecisionType::SALVATION->value;

            $rows[$type] ??= ['decision_type' => $type, 'named' => 0, 'tally' => 0];
            $rows[$type]['named']++;
        }

        foreach ($tallies as $tally) {
            $type = $tally->decision_type->value;

            $rows[$type] ??= ['decision_type' => $type, 'named' => 0, 'tally' => 0];
            $rows[$type]['tally'] += $tally->count;
        }

        return self::fromRows($rows);
    }

    public function totalFor(PRFSoulDecisionType $type): int
    {
        return $this->byDecision[$type->value]['total'] ?? 0;
    }

    /**
     * @return array{total: int, named: int, by_decision: list<array{decision_type: int, label: string, total: int, named: int}>}
     */
    public function toArray(): array
    {
        $byDecision = [];

        foreach ($this->byDecision as $type => $figures) {
            $byDecision[] = [
                'decision_type' => $type,
                'label' => PRFSoulDecisionType::from($type)->getLabel(),
                'total' => $figures['total'],
                'named' => $figures['named'],
            ];
        }

        return [
            'total' => $this->total,
            'named' => $this->named,
            'by_decision' => $byDecision,
        ];
    }
}
