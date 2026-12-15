<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        DB::connection()->getPdo();

        return response()->json([
            'status' => 'ok',
            'provider' => config('helpdesk_llm.provider'),
            'model' => config('helpdesk_llm.anthropic.model'),
        ]);
    }
}
