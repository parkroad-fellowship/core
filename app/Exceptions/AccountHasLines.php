<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Deleting an account with cashbook lines would drop its money out of the cash balances.
 */
class AccountHasLines extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('This account has cashbook lines, so it cannot be deleted. Mark it inactive instead.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'account_has_lines', 'message' => $this->getMessage()], 422);
    }
}
