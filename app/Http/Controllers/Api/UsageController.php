<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LlmUsageLog;
use Illuminate\Http\JsonResponse;

class UsageController extends Controller
{
    public function summary(): JsonResponse
    {
        $totals = LlmUsageLog::query()
            ->selectRaw('COUNT(*) as total_requests')
            ->selectRaw('COALESCE(SUM(input_tokens), 0) as total_input_tokens')
            ->selectRaw('COALESCE(SUM(output_tokens), 0) as total_output_tokens')
            ->selectRaw('COALESCE(SUM(total_tokens), 0) as total_tokens')
            ->selectRaw('COALESCE(SUM(estimated_cost_usd), 0) as total_cost_usd')
            ->selectRaw('COALESCE(AVG(latency_ms), 0) as avg_latency_ms')
            ->first();

        $byStatus = LlmUsageLog::query()
            ->selectRaw('status, COUNT(*) as count, COALESCE(SUM(total_tokens), 0) as tokens')
            ->groupBy('status')
            ->get();

        return response()->json([
            'totals' => [
                'total_requests' => (int) ($totals->total_requests ?? 0),
                'total_input_tokens' => (int) ($totals->total_input_tokens ?? 0),
                'total_output_tokens' => (int) ($totals->total_output_tokens ?? 0),
                'total_tokens' => (int) ($totals->total_tokens ?? 0),
                'total_cost_usd' => round((float) ($totals->total_cost_usd ?? 0), 6),
                'avg_latency_ms' => round((float) ($totals->avg_latency_ms ?? 0), 1),
            ],
            'by_status' => $byStatus,
        ]);
    }
}
