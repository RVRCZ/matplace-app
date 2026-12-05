<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One pass through a model tool with its texts (App\Domain\Generation\PassLog, docs/X.md §11): what was typed, what the
 * reader made of it, why it was refused and what the customer was told. Never a photo, an IP address or an e-mail.
 */
class GenerationPass extends Model
{
    /** Rows older than this are deleted by `matplace:prune` (the privacy page says the same number). */
    public const KEEP_DAYS = 90;

    /** step => what the admin reads */
    public const STEPS = [
        'request' => 'pokus o model',
        'refine' => 'úprava slovy',
        'part_ask' => 'díl: otázka',
        'part_design' => 'díl: návrh',
        'prep' => 'příprava fotky',
        'result' => 'výsledek',
    ];

    /** outcome => what the admin reads */
    public const OUTCOMES = [
        'accepted' => 'přijato',
        'refused' => 'odmítnuto',
        'asked' => 'otázka zákazníkovi',
        'failed' => 'selhalo',
        'finished' => 'hotovo',
        'step' => 'krok',
    ];

    protected $fillable = [
        'page', 'kind', 'step', 'outcome', 'anonymous_session_id', 'user_id', 'is_admin', 'locale', 'http_status', 'error', 'reason_code', 'reason_text',
        'wish', 'prompt', 'pedestal_name', 'pedestal_dedication', 'understood', 'message', 'options', 'prep', 'timings', 'service_error',
        'generation_token', 'duration_ms',
    ];

    protected $casts = ['is_admin' => 'bool', 'understood' => 'array', 'options' => 'array', 'prep' => 'array', 'timings' => 'array', 'http_status' => 'int', 'duration_ms' => 'int'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
