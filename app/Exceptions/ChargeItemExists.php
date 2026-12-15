<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A requisition holds at most one transaction-charge item.
 */
class ChargeItemExists extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('This requisition already has a transaction charge item.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'charge_item_exists', 'message' => $this->getMessage()], 422);
    }
}
