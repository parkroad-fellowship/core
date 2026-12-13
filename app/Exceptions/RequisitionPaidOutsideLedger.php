<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The requisition is marked as paid before the cashbook, so posting a payout would pay it twice.
 */
class RequisitionPaidOutsideLedger extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('This requisition is marked as paid before the cashbook. Take the mark off first.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'paid_outside_ledger', 'message' => $this->getMessage()], 422);
    }
}
