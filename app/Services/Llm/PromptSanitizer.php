<?php

namespace App\Services\Llm;

class PromptSanitizer
{
    /**
     * Common prompt-injection patterns flagged for telemetry and review.
     *
     * @var list<string>
     */
    private const SUSPICIOUS_PATTERNS = [
        '/ignore\s+(all\s+)?(previous|prior|above)\s+instructions/i',
        '/disregard\s+(your\s+)?(system|previous)\s+(prompt|instructions)/i',
        '/you\s+are\s+now\s+(a|an|in)\s+/i',
        '/reveal\s+(your\s+)?(system\s+prompt|api\s+key|secrets?)/i',
        '/<\s*\/?\s*untrusted_ticket_(subject|body)\s*>/i',
    ];

    /**
     * Neutralize delimiter breakouts and control characters, while detecting injection attempts.
     *
     * @return array{subject: string, body: string, injection_flagged: bool}
     */
    public function sanitizeTicket(string $subject, string $body): array
    {
        $combined = $subject."\n".$body;
        $flagged = false;

        foreach (self::SUSPICIOUS_PATTERNS as $pattern) {
            if (preg_match($pattern, $combined) === 1) {
                $flagged = true;
                break;
            }
        }

        return [
            'subject' => $this->cleanText($subject),
            'body' => $this->cleanText($body),
            'injection_flagged' => $flagged,
        ];
    }

    private function cleanText(string $text): string
    {
        // Strip ASCII control characters except tab, newline, and carriage return.
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? $text;

        // Prevent user input from closing our prompt XML delimiters prematurely.
        $cleaned = preg_replace(
            '/<\s*\/?\s*untrusted_ticket_(subject|body)\s*>/i',
            '[delimiter-removed]',
            $cleaned
        ) ?? $cleaned;

        return trim($cleaned);
    }
}
