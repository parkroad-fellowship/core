<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The line belongs to a transfer, refund, requisition payout or pledge instalment, so only that record removes it.
 */
class LedgerLineHasOwner extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct(
            'This line belongs to a transfer, refund, requisition payout or pledge instalment. Change it there.',
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'line_has_owner', 'message' => $this->getMessage()], 422);
    }
}
