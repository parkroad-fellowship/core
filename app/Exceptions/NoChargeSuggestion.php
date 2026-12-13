<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Nothing to add: the requisition has no item that carries a fee.
 */
class NoChargeSuggestion extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('There is no transaction charge to suggest for this requisition.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'no_charge_suggestion', 'message' => $this->getMessage()], 422);
    }
}
