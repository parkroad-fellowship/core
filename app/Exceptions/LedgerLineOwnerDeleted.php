<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Restoring the line would bring back money whose transfer, refund or pledge instalment is gone.
 */
class LedgerLineOwnerDeleted extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct(
            'This line cannot be restored: its transfer, refund or pledge instalment is deleted. Restore that instead.',
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'line_owner_deleted', 'message' => $this->getMessage()], 422);
    }
}
