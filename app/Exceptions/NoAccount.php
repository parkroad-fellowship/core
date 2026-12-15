<?php

namespace App\Exceptions;

use App\Enums\PRFFinancialAccountType;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * There is no active account of the type money is booked into by default. It is still reported:
 * queued postings (online gifts) hit it too.
 */
class NoAccount extends RuntimeException
{
    public function __construct(PRFFinancialAccountType $type)
    {
        parent::__construct("No active {$type->getLabel()} account. Add one under Treasurer → Accounts.");
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'no_account', 'message' => $this->getMessage()], 422);
    }
}
