<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    use HasFactory;

    protected $fillable = [
        'requester_name',
        'requester_email',
        'subject',
        'body',
        'status',
        'category',
        'priority',
        'confidence',
        'classification_reasoning',
        'suggested_reply',
        'injection_flagged',
        'triaged_at',
    ];

    protected function casts(): array
    {
        return [
            'confidence' => 'float',
            'injection_flagged' => 'boolean',
            'triaged_at' => 'datetime',
        ];
    }

    public function usageLogs(): HasMany
    {
        return $this->hasMany(LlmUsageLog::class);
    }
}
