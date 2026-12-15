<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Restoring the line would count an account's opening balance twice: a later one replaced it.
 */
class OpeningBalanceReplaced extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct(
            'This opening balance cannot be restored: it was replaced by a later one. Set the opening balance again instead.',
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'opening_balance_replaced', 'message' => $this->getMessage()], 422);
    }
}
