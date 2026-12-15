<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTicketRequest;
use App\Http\Requests\StreamReplyRequest;
use App\Models\Ticket;
use App\Services\Llm\CostCalculator;
use App\Services\Llm\Exceptions\LlmInvalidOutputException;
use App\Services\Llm\Exceptions\LlmProviderException;
use App\Services\Llm\Exceptions\LlmRateLimitException;
use App\Services\Llm\TicketTriageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TicketController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Ticket::query()->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('category')) {
            $query->where('category', $request->string('category')->toString());
        }
        if ($request->filled('priority')) {
            $query->where('priority', $request->string('priority')->toString());
        }

        $tickets = $query->paginate(min(50, max(1, (int) $request->integer('per_page', 15))));

        return response()->json($tickets);
    }

    public function store(StoreTicketRequest $request, TicketTriageService $triageService): JsonResponse
    {
        $ticket = Ticket::create($request->validated());

        try {
            $result = $triageService->triage($ticket);

            return response()->json([
                'ticket' => $result['ticket'],
                'usage' => $result['usage_log'],
            ], 201);
        } catch (LlmRateLimitException $e) {
            return response()->json([
                'message' => 'LLM provider rate limit exceeded. Please retry shortly.',
                'error' => 'rate_limited',
                'retry_after_seconds' => $e->retryAfterSeconds,
                'ticket' => $ticket->fresh(),
            ], 429)->header('Retry-After', (string) $e->retryAfterSeconds);
        } catch (LlmInvalidOutputException $e) {
            return response()->json([
                'message' => 'LLM returned invalid structured output; ticket classification was not saved.',
                'error' => 'invalid_llm_output',
                'validation_errors' => $e->validationErrors,
                'ticket' => $ticket->fresh(),
            ], 422);
        } catch (LlmProviderException $e) {
            return response()->json([
                'message' => 'Upstream LLM provider error.',
                'error' => 'provider_error',
                'detail' => $e->getMessage(),
                'ticket' => $ticket->fresh(),
            ], 502);
        }
    }

    public function show(Ticket $ticket): JsonResponse
    {
        return response()->json([
            'ticket' => $ticket->load('usageLogs'),
        ]);
    }

    public function streamReply(
        StreamReplyRequest $request,
        Ticket $ticket,
        TicketTriageService $triageService,
        CostCalculator $costCalculator,
    ): StreamedResponse {
        $tone = $request->validated('tone');

        return response()->stream(function () use ($ticket, $tone, $triageService, $costCalculator): void {
            $emit = function (string $event, array $data): void {
                echo "event: {$event}\n";
                echo 'data: '.json_encode($data, JSON_UNESCAPED_SLASHES)."\n\n";
                if (function_exists('flush')) {
                    @flush();
                }
            };

            $emit('start', ['ticket_id' => $ticket->id]);

            try {
                $result = $triageService->streamReply(
                    ticket: $ticket,
                    onDelta: function (string $delta) use ($emit): void {
                        $emit('delta', ['text' => $delta]);
                    },
                    tone: $tone,
                );

                $emit('done', [
                    'ticket_id' => $ticket->id,
                    'model' => $result->model,
                    'input_tokens' => $result->inputTokens,
                    'output_tokens' => $result->outputTokens,
                    'total_tokens' => $result->totalTokens(),
                    'estimated_cost_usd' => $costCalculator->estimateUsd(
                        $result->model,
                        $result->inputTokens,
                        $result->outputTokens
                    ),
                    'latency_ms' => $result->latencyMs,
                    'attempt_count' => $result->attemptCount,
                ]);
            } catch (LlmRateLimitException $e) {
                $emit('error', [
                    'error' => 'rate_limited',
                    'message' => $e->getMessage(),
                    'retry_after_seconds' => $e->retryAfterSeconds,
                ]);
            } catch (LlmProviderException $e) {
                $emit('error', [
                    'error' => 'provider_error',
                    'message' => $e->getMessage(),
                ]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
