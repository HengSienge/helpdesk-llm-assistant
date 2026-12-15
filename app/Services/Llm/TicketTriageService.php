<?php

namespace App\Services\Llm;

use App\Models\LlmUsageLog;
use App\Models\Ticket;
use App\Services\Llm\Contracts\LlmClientInterface;
use App\Services\Llm\Data\LlmCompletionResult;
use App\Services\Llm\Exceptions\LlmInvalidOutputException;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\Exceptions\LlmRateLimitException;
use Illuminate\Support\Facades\DB;

class TicketTriageService
{
    public function __construct(
        private readonly LlmClientInterface $client,
        private readonly PromptSanitizer $sanitizer,
        private readonly TicketTriageValidator $validator,
        private readonly CostCalculator $costCalculator,
    ) {}

    /**
     * Classify a ticket and persist validated output + token telemetry.
     *
     * @return array{ticket: Ticket, usage_log: LlmUsageLog}
     */
    public function triage(Ticket $ticket): array
    {
        $sanitized = $this->sanitizer->sanitizeTicket($ticket->subject, $ticket->body);
        if ($sanitized['injection_flagged'] && ! $ticket->injection_flagged) {
            $ticket->forceFill(['injection_flagged' => true])->save();
        }

        $systemPrompt = (string) config('helpdesk_llm.prompts.triage_system');
        $userPrompt = $this->renderTemplate(
            (string) config('helpdesk_llm.prompts.triage_user_template'),
            [
                'requester_name' => $ticket->requester_name,
                'requester_email' => $ticket->requester_email,
                'subject' => $sanitized['subject'],
                'body' => $sanitized['body'],
            ]
        );

        try {
            $result = $this->client->complete($systemPrompt, $userPrompt);
            $validated = $this->validator->validate($result);
        } catch (LlmInvalidOutputException $e) {
            $this->logUsage(
                ticket: $ticket,
                operation: 'triage',
                model: $e->model !== '' ? $e->model : (string) config('helpdesk_llm.anthropic.model'),
                inputTokens: $e->inputTokens,
                outputTokens: $e->outputTokens,
                latencyMs: $e->latencyMs,
                attemptCount: $e->attemptCount,
                status: 'validation_failed',
                errorCode: 'invalid_structured_output',
                errorMessage: $e->getMessage(),
            );

            $ticket->forceFill(['status' => 'validation_failed'])->save();

            throw $e;
        } catch (LlmRateLimitException $e) {
            $this->logUsage(
                ticket: $ticket,
                operation: 'triage',
                model: (string) config('helpdesk_llm.anthropic.model'),
                inputTokens: 0,
                outputTokens: 0,
                latencyMs: $e->latencyMs,
                attemptCount: $e->attemptCount,
                status: 'rate_limited',
                errorCode: 'rate_limited',
                errorMessage: $e->getMessage(),
            );

            $ticket->forceFill(['status' => 'provider_failed'])->save();

            throw $e;
        } catch (LlmProviderException $e) {
            $this->logUsage(
                ticket: $ticket,
                operation: 'triage',
                model: (string) config('helpdesk_llm.anthropic.model'),
                inputTokens: 0,
                outputTokens: 0,
                latencyMs: $e->latencyMs,
                attemptCount: $e->attemptCount,
                status: 'provider_error',
                errorCode: 'http_'.$e->statusCode,
                errorMessage: $e->getMessage(),
            );

            $ticket->forceFill(['status' => 'provider_failed'])->save();

            throw $e;
        }

        return DB::transaction(function () use ($ticket, $result, $validated): array {
            $ticket->forceFill([
                'status' => 'triaged',
                'category' => $validated['category'],
                'priority' => $validated['priority'],
                'confidence' => $validated['confidence'],
                'classification_reasoning' => $validated['reasoning'],
                'suggested_reply' => $validated['suggested_reply'],
                'triaged_at' => now(),
            ])->save();

            $usageLog = $this->logUsage(
                ticket: $ticket,
                operation: 'triage',
                model: $result->model,
                inputTokens: $result->inputTokens,
                outputTokens: $result->outputTokens,
                latencyMs: $result->latencyMs,
                attemptCount: $result->attemptCount,
                status: 'success',
            );

            return [
                'ticket' => $ticket->fresh(),
                'usage_log' => $usageLog,
            ];
        });
    }

    /**
     * Stream a suggested reply for a ticket, persisting final reply and telemetry.
     *
     * @param  callable(string): void  $onDelta
     */
    public function streamReply(Ticket $ticket, callable $onDelta, ?string $tone = null): LlmCompletionResult
    {
        $sanitized = $this->sanitizer->sanitizeTicket($ticket->subject, $ticket->body);
        $systemPrompt = (string) config('helpdesk_llm.prompts.stream_reply_system');
        $userPrompt = $this->renderTemplate(
            (string) config('helpdesk_llm.prompts.stream_reply_user_template'),
            [
                'category' => $ticket->category ?? 'unclassified',
                'priority' => $ticket->priority ?? 'medium',
                'tone' => $tone ?? 'professional and empathetic',
                'subject' => $sanitized['subject'],
                'body' => $sanitized['body'],
            ]
        );

        try {
            $result = $this->client->stream($systemPrompt, $userPrompt, $onDelta);
        } catch (LlmRateLimitException $e) {
            $this->logUsage(
                ticket: $ticket,
                operation: 'stream_reply',
                model: (string) config('helpdesk_llm.anthropic.model'),
                inputTokens: 0,
                outputTokens: 0,
                latencyMs: $e->latencyMs,
                attemptCount: $e->attemptCount,
                status: 'rate_limited',
                errorCode: 'rate_limited',
                errorMessage: $e->getMessage(),
            );

            throw $e;
        } catch (LlmProviderException $e) {
            $this->logUsage(
                ticket: $ticket,
                operation: 'stream_reply',
                model: (string) config('helpdesk_llm.anthropic.model'),
                inputTokens: 0,
                outputTokens: 0,
                latencyMs: $e->latencyMs,
                attemptCount: $e->attemptCount,
                status: 'provider_error',
                errorCode: 'http_'.$e->statusCode,
                errorMessage: $e->getMessage(),
            );

            throw $e;
        }

        DB::transaction(function () use ($ticket, $result): void {
            if (trim($result->text) !== '') {
                $ticket->forceFill([
                    'suggested_reply' => trim($result->text),
                ])->save();
            }

            $this->logUsage(
                ticket: $ticket,
                operation: 'stream_reply',
                model: $result->model,
                inputTokens: $result->inputTokens,
                outputTokens: $result->outputTokens,
                latencyMs: $result->latencyMs,
                attemptCount: $result->attemptCount,
                status: 'success',
            );
        });

        return $result;
    }

    private function logUsage(
        Ticket $ticket,
        string $operation,
        string $model,
        int $inputTokens,
        int $outputTokens,
        int $latencyMs,
        int $attemptCount,
        string $status,
        ?string $errorCode = null,
        ?string $errorMessage = null,
    ): LlmUsageLog {
        return LlmUsageLog::create([
            'ticket_id' => $ticket->id,
            'operation' => $operation,
            'provider' => $this->client->provider(),
            'model' => $model,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'total_tokens' => $inputTokens + $outputTokens,
            'estimated_cost_usd' => $this->costCalculator->estimateUsd($model, $inputTokens, $outputTokens),
            'latency_ms' => $latencyMs,
            'attempt_count' => $attemptCount,
            'status' => $status,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
        ]);
    }

    /**
     * @param  array<string, string>  $replacements
     */
    private function renderTemplate(string $template, array $replacements): string
    {
        $pairs = [];
        foreach ($replacements as $key => $value) {
            $pairs[':'.$key] = $value;
        }

        return strtr($template, $pairs);
    }
}
