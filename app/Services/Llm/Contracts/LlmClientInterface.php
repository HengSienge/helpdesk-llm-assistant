<?php

namespace App\Services\Llm\Contracts;

use App\Services\Llm\Data\LlmCompletionResult;

interface LlmClientInterface
{
    public function provider(): string;

    /**
     * Execute a non-streaming completion request.
     *
     * @param  array<string, mixed>  $options
     */
    public function complete(string $systemPrompt, string $userPrompt, array $options = []): LlmCompletionResult;

    /**
     * Execute a streaming completion request and invoke $onDelta for each text chunk.
     *
     * @param  callable(string): void  $onDelta
     * @param  array<string, mixed>  $options
     */
    public function stream(string $systemPrompt, string $userPrompt, callable $onDelta, array $options = []): LlmCompletionResult;
}
