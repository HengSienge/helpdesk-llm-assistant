<?php

namespace Tests\Unit;

use App\Services\Llm\Data\LlmCompletionResult;
use App\Services\Llm\Exceptions\LlmInvalidOutputException;
use App\Services\Llm\TicketTriageValidator;
use Tests\TestCase;

class TicketTriageValidatorTest extends TestCase
{
    public function test_it_accepts_valid_structured_json_even_inside_code_fences(): void
    {
        $validator = new TicketTriageValidator;
        $result = new LlmCompletionResult(
            text: "```json\n".json_encode([
                'category' => 'network',
                'priority' => 'high',
                'confidence' => 0.92,
                'reasoning' => 'User reports recurring VPN DNS timeout.',
                'suggested_reply' => 'Please flush your DNS cache and reconnect to WireGuard.',
            ])."\n```",
            model: 'claude-sonnet-4-20250514',
            inputTokens: 120,
            outputTokens: 60,
            latencyMs: 420,
            attemptCount: 1,
        );

        $validated = $validator->validate($result);

        $this->assertSame('network', $validated['category']);
        $this->assertSame('high', $validated['priority']);
        $this->assertSame(0.92, $validated['confidence']);
    }

    public function test_it_rejects_malformed_json(): void
    {
        $validator = new TicketTriageValidator;
        $result = new LlmCompletionResult(
            text: 'Here is your ticket reply without JSON.',
            model: 'claude-sonnet-4-20250514',
            inputTokens: 100,
            outputTokens: 20,
            latencyMs: 300,
            attemptCount: 1,
        );

        $this->expectException(LlmInvalidOutputException::class);
        $validator->validate($result);
    }

    public function test_it_rejects_disallowed_category_and_priority(): void
    {
        $validator = new TicketTriageValidator;
        $result = new LlmCompletionResult(
            text: json_encode([
                'category' => 'alien_invasion',
                'priority' => 'cosmic',
                'confidence' => 1.8,
                'reasoning' => 'Bad enum values.',
                'suggested_reply' => 'This should never reach the database.',
            ]),
            model: 'claude-sonnet-4-20250514',
            inputTokens: 100,
            outputTokens: 30,
            latencyMs: 250,
            attemptCount: 1,
        );

        $this->expectException(LlmInvalidOutputException::class);
        $validator->validate($result);
    }
}
