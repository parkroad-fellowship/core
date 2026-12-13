<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Restoring the line would pay a requisition that is no longer waiting for this payout.
 */
class RequisitionPayoutNotRestorable extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct(
            'This payout cannot be restored: the requisition is no longer approved and unpaid, or the payout line it was charged on is deleted.',
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'payout_not_restorable', 'message' => $this->getMessage()], 422);
    }
}
