<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Recall is for changing one's mind before the money goes out.
 */
class RequisitionRecallAfterPayment extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct("This has already been paid out, so it can't be recalled.");
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'paid_out', 'message' => $this->getMessage()], 422);
    }
}
