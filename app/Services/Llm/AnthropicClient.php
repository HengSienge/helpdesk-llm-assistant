<?php

namespace App\Services\Llm;

use App\Services\Llm\Contracts\LlmClientInterface;
use App\Services\Llm\Data\LlmCompletionResult;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\Exceptions\LlmRateLimitException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Psr\Http\Message\StreamInterface;

class AnthropicClient implements LlmClientInterface
{
    public function provider(): string
    {
        return 'anthropic';
    }

    public function complete(string $systemPrompt, string $userPrompt, array $options = []): LlmCompletionResult
    {
        $model = (string) ($options['model'] ?? config('helpdesk_llm.anthropic.model'));
        $payload = $this->buildPayload($model, $systemPrompt, $userPrompt, false, $options);

        [$response, $attempts, $latencyMs] = $this->sendWithRetry($payload, false);

        $data = $response->json();
        $text = $this->extractTextContent($data);

        return new LlmCompletionResult(
            text: $text,
            model: (string) ($data['model'] ?? $model),
            inputTokens: (int) ($data['usage']['input_tokens'] ?? 0),
            outputTokens: (int) ($data['usage']['output_tokens'] ?? 0),
            latencyMs: $latencyMs,
            attemptCount: $attempts,
        );
    }

    public function stream(string $systemPrompt, string $userPrompt, callable $onDelta, array $options = []): LlmCompletionResult
    {
        $model = (string) ($options['model'] ?? config('helpdesk_llm.anthropic.model'));
        $payload = $this->buildPayload($model, $systemPrompt, $userPrompt, true, $options);

        [$response, $attempts, $latencyMs] = $this->sendWithRetry($payload, true);

        $body = $response->toPsrResponse()->getBody();
        $parsed = $this->consumeSseStream($body, $onDelta, $model);

        return new LlmCompletionResult(
            text: $parsed['text'],
            model: $parsed['model'],
            inputTokens: $parsed['input_tokens'],
            outputTokens: $parsed['output_tokens'],
            latencyMs: $latencyMs,
            attemptCount: $attempts,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function buildPayload(string $model, string $systemPrompt, string $userPrompt, bool $stream, array $options): array
    {
        $payload = [
            'model' => $model,
            'max_tokens' => (int) ($options['max_tokens'] ?? config('helpdesk_llm.anthropic.max_tokens', 800)),
            'system' => $systemPrompt,
            'messages' => [
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];

        if ($stream) {
            $payload['stream'] = true;
        }

        return $payload;
    }

    /**
     * Execute HTTP POST with exponential backoff + jitter on transient errors and 429 rate limits.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: Response, 1: int, 2: int}
     */
    private function sendWithRetry(array $payload, bool $stream): array
    {
        $apiKey = (string) config('helpdesk_llm.anthropic.api_key');
        if ($apiKey === '') {
            throw new LlmProviderException('ANTHROPIC_API_KEY is not configured.', 500);
        }

        $baseUrl = rtrim((string) config('helpdesk_llm.anthropic.base_url'), '/');
        $endpoint = "{$baseUrl}/messages";
        $maxAttempts = max(1, (int) config('helpdesk_llm.retry.max_attempts', 3));
        $startedAt = hrtime(true);

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $request = $this->baseRequest($apiKey, $stream);
                $response = $request->post($endpoint, $payload);
            } catch (ConnectionException $e) {
                if ($attempt >= $maxAttempts) {
                    throw new LlmProviderException(
                        message: 'LLM request timed out or failed to connect: '.$e->getMessage(),
                        statusCode: 504,
                        attemptCount: $attempt,
                        latencyMs: $this->elapsedMs($startedAt),
                        previous: $e,
                    );
                }

                $this->sleepBackoff($attempt, null);

                continue;
            }

            if ($response->successful()) {
                return [$response, $attempt, $this->elapsedMs($startedAt)];
            }

            $status = $response->status();

            if ($status === 429) {
                $retryAfter = $this->parseRetryAfter($response);
                if ($attempt >= $maxAttempts) {
                    throw new LlmRateLimitException(
                        message: 'Anthropic API rate limit exceeded after retries.',
                        retryAfterSeconds: $retryAfter ?? 30,
                        attemptCount: $attempt,
                        latencyMs: $this->elapsedMs($startedAt),
                    );
                }

                $this->sleepBackoff($attempt, $retryAfter);

                continue;
            }

            if ($this->isTransientStatus($status) && $attempt < $maxAttempts) {
                $this->sleepBackoff($attempt, null);

                continue;
            }

            $errorMessage = (string) ($response->json('error.message') ?? $response->body());
            throw new LlmProviderException(
                message: "Anthropic API returned HTTP {$status}: {$errorMessage}",
                statusCode: $status >= 400 ? $status : 502,
                attemptCount: $attempt,
                latencyMs: $this->elapsedMs($startedAt),
            );
        }

        throw new LlmProviderException('Unexpected retry loop exit.', 502, $maxAttempts, $this->elapsedMs($startedAt));
    }

    private function baseRequest(string $apiKey, bool $stream): PendingRequest
    {
        $request = Http::withHeaders([
            'x-api-key' => $apiKey,
            'anthropic-version' => (string) config('helpdesk_llm.anthropic.version', '2023-06-01'),
            'accept' => $stream ? 'text/event-stream' : 'application/json',
        ])
            ->connectTimeout((int) config('helpdesk_llm.anthropic.connect_timeout_seconds', 5))
            ->timeout((int) config('helpdesk_llm.anthropic.timeout_seconds', 20));

        if ($stream) {
            $request = $request->withOptions(['stream' => true]);
        }

        return $request;
    }

    private function isTransientStatus(int $status): bool
    {
        return in_array($status, [408, 409, 500, 502, 503, 504, 529], true);
    }

    private function parseRetryAfter(Response $response): ?int
    {
        $header = $response->header('Retry-After');
        if (is_string($header) && is_numeric($header)) {
            return max(1, (int) $header);
        }

        return null;
    }

    private function sleepBackoff(int $attempt, ?int $retryAfterSeconds): void
    {
        $baseMs = (int) config('helpdesk_llm.retry.base_delay_ms', 400);
        $maxMs = (int) config('helpdesk_llm.retry.max_delay_ms', 5000);
        $useJitter = (bool) config('helpdesk_llm.retry.jitter', true);

        if ($retryAfterSeconds !== null) {
            $delayMs = min($maxMs, $retryAfterSeconds * 1000);
        } else {
            $exponential = $baseMs * (2 ** ($attempt - 1));
            $jitterMs = $useJitter ? random_int(0, (int) max(1, $baseMs / 2)) : 0;
            $delayMs = min($maxMs, $exponential + $jitterMs);
        }

        Sleep::usleep($delayMs * 1000);
    }

    private function extractTextContent(mixed $data): string
    {
        if (! is_array($data) || ! isset($data['content']) || ! is_array($data['content'])) {
            return '';
        }

        $chunks = [];
        foreach ($data['content'] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $chunks[] = $block['text'];
            }
        }

        return implode('', $chunks);
    }

    /**
     * Parse Anthropic SSE stream events and forward text deltas to callback.
     *
     * @param  callable(string): void  $onDelta
     * @return array{text: string, model: string, input_tokens: int, output_tokens: int}
     */
    private function consumeSseStream(StreamInterface $stream, callable $onDelta, string $fallbackModel): array
    {
        $buffer = '';
        $fullText = '';
        $model = $fallbackModel;
        $inputTokens = 0;
        $outputTokens = 0;

        while (! $stream->eof()) {
            $chunk = $stream->read(1024);
            if ($chunk === '') {
                break;
            }

            $buffer .= str_replace("\r\n", "\n", $chunk);

            while (($pos = strpos($buffer, "\n\n")) !== false) {
                $rawEvent = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 2);
                $this->processSseEvent($rawEvent, $onDelta, $fullText, $model, $inputTokens, $outputTokens);
            }
        }

        if (trim($buffer) !== '') {
            $this->processSseEvent($buffer, $onDelta, $fullText, $model, $inputTokens, $outputTokens);
        }

        return [
            'text' => $fullText,
            'model' => $model,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
        ];
    }

    /**
     * @param  callable(string): void  $onDelta
     */
    private function processSseEvent(
        string $rawEvent,
        callable $onDelta,
        string &$fullText,
        string &$model,
        int &$inputTokens,
        int &$outputTokens,
    ): void {
        $eventName = '';
        $dataLines = [];

        foreach (explode("\n", $rawEvent) as $line) {
            if (str_starts_with($line, 'event:')) {
                $eventName = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $dataLines[] = trim(substr($line, 5));
            }
        }

        if ($dataLines === []) {
            return;
        }

        $json = implode("\n", $dataLines);
        $payload = json_decode($json, true);
        if (! is_array($payload)) {
            return;
        }

        $type = $eventName !== '' ? $eventName : (string) ($payload['type'] ?? '');

        if ($type === 'message_start') {
            $model = (string) ($payload['message']['model'] ?? $model);
            $inputTokens = (int) ($payload['message']['usage']['input_tokens'] ?? $inputTokens);
        } elseif ($type === 'content_block_delta') {
            $deltaText = $payload['delta']['text'] ?? null;
            if (is_string($deltaText) && $deltaText !== '') {
                $fullText .= $deltaText;
                $onDelta($deltaText);
            }
        } elseif ($type === 'message_delta') {
            $outputTokens = (int) ($payload['usage']['output_tokens'] ?? $outputTokens);
        } elseif ($type === 'error') {
            $message = (string) ($payload['error']['message'] ?? 'Streaming error from Anthropic API.');
            throw new LlmProviderException($message, 502);
        }
    }

    private function elapsedMs(int $startedAtNs): int
    {
        return (int) max(1, round((hrtime(true) - $startedAtNs) / 1_000_000));
    }
}
