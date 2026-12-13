<?php

namespace App\Exceptions;

use App\Enums\PRFReceiptChannel;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/**
 * The receipt has no usable email or phone number for the chosen channel.
 */
class NoContact extends InvalidArgumentException implements ShouldntReport
{
    public function __construct(PRFReceiptChannel $channel)
    {
        parent::__construct("No {$channel->getLabel()} contact to send the receipt to.");
    }

    public function render(): JsonResponse
    {
        return response()->json(['code' => 'no_contact', 'message' => $this->getMessage()], 422);
    }
}
