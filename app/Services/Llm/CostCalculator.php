<?php

namespace App\Services\Llm;

class CostCalculator
{
    public function estimateUsd(string $model, int $inputTokens, int $outputTokens): float
    {
        $pricing = config("helpdesk_llm.pricing.{$model}")
            ?? config('helpdesk_llm.pricing.default', [
                'input_per_million' => 3.00,
                'output_per_million' => 15.00,
            ]);

        $inputCost = ($inputTokens / 1_000_000) * (float) ($pricing['input_per_million'] ?? 0);
        $outputCost = ($outputTokens / 1_000_000) * (float) ($pricing['output_per_million'] ?? 0);

        return round($inputCost + $outputCost, 6);
    }
}
