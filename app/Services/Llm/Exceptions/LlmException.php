<?php

namespace App\Services\Llm\Exceptions;

use RuntimeException;

class LlmException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $attemptCount = 1,
        public readonly int $latencyMs = 0,
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
