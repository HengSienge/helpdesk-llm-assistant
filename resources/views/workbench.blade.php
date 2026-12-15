<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>IT Helpdesk Ticket Assistant</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen antialiased">
    <div class="max-w-5xl mx-auto px-4 py-10">
        <header class="mb-8 flex flex-wrap items-center justify-between gap-4 border-b border-slate-800 pb-6">
            <div>
                <span class="inline-flex items-center rounded-full bg-indigo-500/10 px-3 py-1 text-xs font-medium text-indigo-300 ring-1 ring-inset ring-indigo-500/30">
                    Laravel + Anthropic Messages API
                </span>
                <h1 class="mt-2 text-2xl font-bold tracking-tight text-white">IT Helpdesk Ticket Assistant</h1>
                <p class="text-sm text-slate-400">Structured triage classification, SSE reply streaming, and token/cost telemetry.</p>
            </div>
            <div id="usage-pill" class="rounded-lg bg-slate-900 border border-slate-800 px-4 py-2 text-xs text-slate-300">
                Loading usage stats...
            </div>
        </header>

        <div class="grid gap-8 lg:grid-cols-2">
            <section class="rounded-xl bg-slate-900 border border-slate-800 p-6">
                <h2 class="text-lg font-semibold text-white mb-4">Submit Support Request</h2>
                <form id="ticket-form" class="space-y-4">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="block text-xs font-medium text-slate-300 mb-1">Requester Name</label>
                            <input name="requester_name" required value="Sokha Meas" class="w-full rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-300 mb-1">Requester Email</label>
                            <input name="requester_email" type="email" required value="sokha@campus.edu" class="w-full rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none">
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-300 mb-1">Subject</label>
                        <input name="subject" required value="VPN disconnects every 5 minutes on macOS" class="w-full rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-300 mb-1">Description</label>
                        <textarea name="body" rows="4" required class="w-full rounded-lg bg-slate-950 border border-slate-700 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none">Whenever I connect to the campus WireGuard VPN from home, the tunnel drops after 5 minutes with a DNS timeout.</textarea>
                    </div>
                    <div class="flex items-center gap-3">
                        <button type="submit" class="rounded-lg bg-indigo-600 hover:bg-indigo-500 px-4 py-2 text-sm font-medium text-white transition">
                            Classify &amp; Draft Reply
                        </button>
                        <button type="button" id="stream-btn" disabled class="rounded-lg bg-slate-800 hover:bg-slate-700 disabled:opacity-40 px-4 py-2 text-sm font-medium text-slate-200 transition">
                            Stream Fresh Reply (SSE)
                        </button>
                    </div>
                </form>
                <div id="status-msg" class="mt-4 text-xs text-slate-400"></div>
            </section>

            <section class="rounded-xl bg-slate-900 border border-slate-800 p-6 flex flex-col">
                <h2 class="text-lg font-semibold text-white mb-4">Triage Output</h2>
                <div class="grid grid-cols-3 gap-3 mb-4">
                    <div class="rounded-lg bg-slate-950 border border-slate-800 p-3">
                        <div class="text-[11px] uppercase text-slate-400">Category</div>
                        <div id="out-category" class="mt-1 text-sm font-semibold text-indigo-300">—</div>
                    </div>
                    <div class="rounded-lg bg-slate-950 border border-slate-800 p-3">
                        <div class="text-[11px] uppercase text-slate-400">Priority</div>
                        <div id="out-priority" class="mt-1 text-sm font-semibold text-amber-300">—</div>
                    </div>
                    <div class="rounded-lg bg-slate-950 border border-slate-800 p-3">
                        <div class="text-[11px] uppercase text-slate-400">Confidence</div>
                        <div id="out-confidence" class="mt-1 text-sm font-semibold text-emerald-300">—</div>
                    </div>
                </div>
                <div class="mb-4">
                    <div class="text-xs font-medium text-slate-400 mb-1">Reasoning</div>
                    <p id="out-reasoning" class="text-sm text-slate-300 bg-slate-950 border border-slate-800 rounded-lg p-3 min-h-[56px]">—</p>
                </div>
                <div class="flex-1 flex flex-col">
                    <div class="text-xs font-medium text-slate-400 mb-1">Suggested Reply (Live SSE Stream Target)</div>
                    <pre id="out-reply" class="flex-1 whitespace-pre-wrap text-sm text-slate-200 bg-slate-950 border border-slate-800 rounded-lg p-3 min-h-[150px] font-sans">—</pre>
                </div>
            </section>
        </div>
    </div>

    <script>
        let currentTicketId = null;

        async function refreshUsage() {
            const res = await fetch('/api/usage/summary');
            if (!res.ok) return;
            const data = await res.json();
            const t = data.totals;
            document.getElementById('usage-pill').textContent =
                `Requests: ${t.total_requests} | Tokens: ${t.total_tokens} | Cost: $${Number(t.total_cost_usd).toFixed(5)}`;
        }

        document.getElementById('ticket-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const status = document.getElementById('status-msg');
            status.textContent = 'Submitting and running structured LLM triage...';
            const formData = Object.fromEntries(new FormData(e.target).entries());

            const res = await fetch('/api/tickets', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(formData),
            });
            const data = await res.json();
            if (!res.ok) {
                status.textContent = `Error ${res.status}: ${data.message || 'Request failed'}`;
                return;
            }

            currentTicketId = data.ticket.id;
            document.getElementById('stream-btn').disabled = false;
            document.getElementById('out-category').textContent = data.ticket.category;
            document.getElementById('out-priority').textContent = data.ticket.priority;
            document.getElementById('out-confidence').textContent = data.ticket.confidence;
            document.getElementById('out-reasoning').textContent = data.ticket.classification_reasoning;
            document.getElementById('out-reply').textContent = data.ticket.suggested_reply;
            status.textContent = `Ticket #${currentTicketId} triaged (${data.usage.total_tokens} tokens, $${data.usage.estimated_cost_usd}).`;
            refreshUsage();
        });

        document.getElementById('stream-btn').addEventListener('click', async () => {
            if (!currentTicketId) return;
            const replyEl = document.getElementById('out-reply');
            const status = document.getElementById('status-msg');
            replyEl.textContent = '';
            status.textContent = 'Streaming SSE reply...';

            const res = await fetch(`/api/tickets/${currentTicketId}/reply/stream`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ tone: 'technical' }),
            });

            const reader = res.body.getReader();
            const decoder = new TextDecoder();
            let buffer = '';

            while (true) {
                const { done, value } = await reader.read();
                if (done) break;
                buffer += decoder.decode(value, { stream: true });
                const parts = buffer.split('\n\n');
                buffer = parts.pop();
                for (const block of parts) {
                    const eventLine = block.split('\n').find(l => l.startsWith('event:'));
                    const dataLine = block.split('\n').find(l => l.startsWith('data:'));
                    if (!dataLine) continue;
                    const eventName = eventLine ? eventLine.slice(6).trim() : 'message';
                    const payload = JSON.parse(dataLine.slice(5).trim());
                    if (eventName === 'delta') {
                        replyEl.textContent += payload.text;
                    } else if (eventName === 'done') {
                        status.textContent = `Streamed ${payload.total_tokens} tokens ($${payload.estimated_cost_usd}) in ${payload.latency_ms}ms.`;
                        refreshUsage();
                    } else if (eventName === 'error') {
                        status.textContent = `Stream error: ${payload.message}`;
                    }
                }
            }
        });

        refreshUsage();
    </script>
</body>
</html>
