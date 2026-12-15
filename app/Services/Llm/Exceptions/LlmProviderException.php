<?php

namespace App\Services\Llm\Exceptions;

class LlmProviderException extends LlmException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 502,
        int $attemptCount = 1,
        int $latencyMs = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $attemptCount, $latencyMs, $statusCode, $previous);
    }
}
