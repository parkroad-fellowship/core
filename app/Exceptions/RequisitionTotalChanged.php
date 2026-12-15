<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The approver was shown a total that is no longer the requisition's total.
 */
class RequisitionTotalChanged extends RuntimeException implements ShouldntReport
{
    public function __construct(
        public int $totalAmount,
    ) {
        parent::__construct('The total changed. Look again before approving.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'code' => 'total_changed',
            'message' => $this->getMessage(),
            'total_amount' => $this->totalAmount,
        ], 409);
    }
}
