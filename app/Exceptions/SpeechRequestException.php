<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Azure Speech refused a request.
 */
class SpeechRequestException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        ?string $errorCode = null,
    ) {
        parent::__construct(
            "Azure Speech request failed with status {$status} (" . ($errorCode ?? 'no error code') . ').',
        );
    }
}
