# IT Helpdesk Ticket Assistant

Laravel + MySQL + Docker API that classifies IT support tickets into validated JSON metadata, streams drafted replies over Server-Sent Events (SSE), and logs token usage and USD cost per request.

![Architecture Flow](docs/architecture.svg)

## Setup in 3 Commands

```bash
cp .env.example .env   # optionally set ANTHROPIC_API_KEY=sk-ant-...
docker compose up --build -d
```

Then open [http://localhost:8000](http://localhost:8000) for the live triage & SSE streaming workbench, or run the full automated test suite locally without an API key:

```bash
php artisan test
```

## Key Features & Endpoints

| Endpoint | Purpose |
| --- | --- |
| `GET /api/health` | Database connectivity and active LLM model check |
| `GET /api/tickets` | Paginated tickets filtered by `status`, `category`, `priority` |
| `POST /api/tickets` | Validates input, runs structured LLM triage, persists validated classification & telemetry |
| `GET /api/tickets/{id}` | Returns ticket details with all `llm_usage_logs` attempts |
| `POST /api/tickets/{id}/reply/stream` | Streams drafted reply chunks as `text/event-stream` (`start`, `delta`, `done`, `error`) |
| `GET /api/usage/summary` | Aggregates total requests, input/output tokens, USD cost, and average latency |

## Design Decisions

1. **Validation Gate Before Persistence (`TicketTriageValidator`)**: Raw LLM output is parsed (`JSON_THROW_ON_ERROR`) and checked with Laravel `Validator` against strict allowlists (`category`, `priority`, `confidence` in `0..1`, `reasoning`, `suggested_reply`). If the model emits malformed JSON or an unknown enum, `tickets` keeps `null` classification fields and status `validation_failed`, while `llm_usage_logs` still records the tokens consumed.
2. **Resilient HTTP Client (`AnthropicClient`)**: Configured with explicit connect/request timeouts and exponential backoff with jitter across transient errors (`408`, `409`, `429`, `500`, `502`, `503`, `504`, `529`, and connection timeouts). On HTTP `429`, the client honours `Retry-After` headers and surfaces a structured `429` JSON response with `Retry-After` if retries are exhausted.
3. **True SSE Streaming**: `POST /api/tickets/{id}/reply/stream` opens a streamed PSR-7 body from Anthropic's Messages API (`stream: true`), parses `message_start`, `content_block_delta`, and `message_delta` events incrementally, emits `event: delta` frames to the client, and saves the final reply and token cost upon completion.
4. **Config-Driven Prompts & Pricing**: System prompts, user templates, allowed enums, retry parameters, and per-1M-token pricing live in `config/helpdesk_llm.php`, while API keys live strictly in `.env`.
5. **Deterministic Test Suite (`Http::fake()` & `Sleep::fake()`)**: All 13 unit and feature tests mock Anthropic HTTP responses and retry sleeps so CI and reviewers can verify structured validation, retry backoff, `429` handling, SSE streaming, and injection flagging with zero external calls.

## Prompt Injection & Safety

Because end users control ticket `subject` and `body`, untrusted input is never concatenated straight into system instructions:
- **Role & Delimiter Isolation**: System instructions remain in Anthropic's `system` parameter, while ticket text is wrapped inside `<untrusted_ticket_subject>` and `<untrusted_ticket_body>` tags with explicit instructions to treat tag contents strictly as data.
- **Breakout Neutralization & Flagging (`PromptSanitizer`)**: Strips non-printable control characters, neutralizes attempts to inject closing delimiter tags (`</untrusted_ticket_body>` -> `[delimiter-removed]`), and flags common instruction-override phrases (`injection_flagged = true`) for human review without silently dropping legitimate tickets.
- **Database Schema Boundary**: Even if a prompt injection manipulates the LLM into returning unexpected fields or categories, `TicketTriageValidator` rejects any output outside the strict schema before any write reaches MySQL.
