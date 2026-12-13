<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Recalling a paid-out requisition removes lines from the cashbook, which needs the right to.
 */
class RequisitionRecallNeedsCashbook extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('This requisition is paid out. Ask the treasurer to recall it.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'paid_out', 'message' => $this->getMessage()], 422);
    }
}
