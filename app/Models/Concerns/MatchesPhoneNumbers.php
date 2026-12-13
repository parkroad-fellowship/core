<?php

namespace App\Models\Concerns;

use App\Helpers\Utils;
use Illuminate\Database\Eloquent\Builder;

/**
 * Phone numbers are stored as they were typed, so they are matched on their digits.
 */
trait MatchesPhoneNumbers
{
    /**
     * A prefilter on the last nine digits, ignoring separators. Several numbers can share them, so
     * confirm each result with `Utils::toE164`.
     *
     * @param  Builder<static>  $query
     */
    protected function wherePhoneDigits(Builder $query, string $column, string $e164): void
    {
        $digits = $query->getQuery()->getGrammar()->wrap($column);

        foreach ([' ', '-', '(', ')', '.'] as $separator) {
            $digits = "REPLACE({$digits}, '{$separator}', '')";
        }

        $query->whereRaw("{$digits} LIKE ?", ['%' . substr($e164, -9)]);
    }
}
