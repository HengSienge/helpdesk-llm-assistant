<?php

namespace App\Services\Llm;

use App\Services\Llm\Data\LlmCompletionResult;
use App\Services\Llm\Exceptions\LlmInvalidOutputException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;

class TicketTriageValidator
{
    /**
     * Validate and normalize structured JSON output before persisting to MySQL.
     *
     * @return array{category: string, priority: string, confidence: float, reasoning: string, suggested_reply: string}
     */
    public function validate(LlmCompletionResult $result): array
    {
        $payload = $this->stripCodeFences($result->text);

        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new LlmInvalidOutputException(
                message: 'Model output is not valid JSON: '.$e->getMessage(),
                rawOutput: $result->text,
                validationErrors: ['json' => [$e->getMessage()]],
                model: $result->model,
                inputTokens: $result->inputTokens,
                outputTokens: $result->outputTokens,
                attemptCount: $result->attemptCount,
                latencyMs: $result->latencyMs,
            );
        }

        if (! is_array($decoded)) {
            throw new LlmInvalidOutputException(
                message: 'Model output JSON root must be an object.',
                rawOutput: $result->text,
                validationErrors: ['json' => ['Expected JSON object at root.']],
                model: $result->model,
                inputTokens: $result->inputTokens,
                outputTokens: $result->outputTokens,
                attemptCount: $result->attemptCount,
                latencyMs: $result->latencyMs,
            );
        }

        $validator = Validator::make($decoded, [
            'category' => ['required', 'string', Rule::in(config('helpdesk_llm.allowed_categories'))],
            'priority' => ['required', 'string', Rule::in(config('helpdesk_llm.allowed_priorities'))],
            'confidence' => ['required', 'numeric', 'min:0', 'max:1'],
            'reasoning' => ['required', 'string', 'min:5', 'max:1000'],
            'suggested_reply' => ['required', 'string', 'min:10', 'max:4000'],
        ]);

        if ($validator->fails()) {
            throw new LlmInvalidOutputException(
                message: 'Model output failed structured schema validation.',
                rawOutput: $result->text,
                validationErrors: $validator->errors()->toArray(),
                model: $result->model,
                inputTokens: $result->inputTokens,
                outputTokens: $result->outputTokens,
                attemptCount: $result->attemptCount,
                latencyMs: $result->latencyMs,
            );
        }

        $validated = $validator->validated();

        return [
            'category' => $validated['category'],
            'priority' => $validated['priority'],
            'confidence' => round((float) $validated['confidence'], 2),
            'reasoning' => trim($validated['reasoning']),
            'suggested_reply' => trim($validated['suggested_reply']),
        ];
    }

    private function stripCodeFences(string $text): string
    {
        $trimmed = trim($text);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $trimmed, $matches) === 1) {
            return trim($matches[1]);
        }

        return $trimmed;
    }
}
