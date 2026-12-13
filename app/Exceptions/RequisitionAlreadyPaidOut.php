<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The requisition already has a payout in the cashbook.
 */
class RequisitionAlreadyPaidOut extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('This requisition is already marked as paid out.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'already_paid_out', 'message' => $this->getMessage()], 422);
    }
}
