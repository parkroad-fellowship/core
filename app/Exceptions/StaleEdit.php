<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The record changed after the person saw what they edited, so writing their edit would lose
 * the newer one.
 */
class StaleEdit extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct(
            'Someone else changed this after you opened it. Discard your change to see theirs, then edit again.',
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'stale', 'message' => $this->getMessage()], 409);
    }
}
