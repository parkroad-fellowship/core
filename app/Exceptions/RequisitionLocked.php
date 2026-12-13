<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Items and payment details of an approved requisition cannot change: its credit is already booked.
 */
class RequisitionLocked extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('This requisition is approved. Recall it before changing it.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'requisition_locked', 'message' => $this->getMessage()], 422);
    }
}
