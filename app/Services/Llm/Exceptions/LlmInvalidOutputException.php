<?php

namespace App\Services\Llm\Exceptions;

class LlmInvalidOutputException extends LlmException
{
    /**
     * @param  array<string, list<string>>  $validationErrors
     */
    public function __construct(
        string $message,
        public readonly string $rawOutput,
        public readonly array $validationErrors = [],
        public readonly string $model = '',
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        int $attemptCount = 1,
        int $latencyMs = 0,
    ) {
        parent::__construct($message, $attemptCount, $latencyMs, 422);
    }
}
