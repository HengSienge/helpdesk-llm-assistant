<?php

namespace App\Services\Llm\Data;

readonly class LlmCompletionResult
{
    public function __construct(
        public string $text,
        public string $model,
        public int $inputTokens,
        public int $outputTokens,
        public int $latencyMs,
        public int $attemptCount,
    ) {}

    public function totalTokens(): int
    {
        return $this->inputTokens + $this->outputTokens;
    }
}
