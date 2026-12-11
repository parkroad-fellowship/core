<?php

namespace App\Exceptions;

use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/**
 * AI is paused: the monthly budget was reached and the cost guard switched Foundry off.
 */
class AIUnavailableException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('AI is paused until the 1st: monthly budget reached.', previous: $previous);
    }

    /**
     * The cost guard switches AI back on at 00:10 UTC on the 1st. That can take a while, so a
     * refusal in the hours just after is retried shortly instead of waiting another month.
     */
    public function pausedUntil(): CarbonImmutable
    {
        $now = CarbonImmutable::now('UTC');
        $reset = $now->startOfMonth()->addMinutes(10);

        return match (true) {
            $now->lessThan($reset) => $reset,
            $now->day === 1 && $now->hour < 6 => $now->addMinutes(15),
            default => $reset->addMonthNoOverflow(),
        };
    }
}
