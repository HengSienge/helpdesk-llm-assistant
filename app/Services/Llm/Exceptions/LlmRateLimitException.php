<?php

namespace App\Services\Llm\Exceptions;

class LlmRateLimitException extends LlmException
{
    public function __construct(
        string $message,
        public readonly int $retryAfterSeconds = 30,
        int $attemptCount = 1,
        int $latencyMs = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $attemptCount, $latencyMs, 429, $previous);
    }
}
