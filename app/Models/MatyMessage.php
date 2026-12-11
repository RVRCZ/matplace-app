<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a talk with Maty: what the visitor wrote (`user`, with the state of the page it came with), what Maty answered
 * (`maty`: the sentence, the buttons offered, the signal for us, the tokens and the time; `fixed` when the sentence is a fixed
 * one because the model failed or a limit was reached), or a button of hers the visitor pressed (`event`).
 */
class MatyMessage extends Model
{
    public const UPDATED_AT = null;

    public const ROLE_USER = 'user';

    public const ROLE_MATY = 'maty';

    public const ROLE_EVENT = 'event';

    protected $fillable = ['maty_talk_id', 'role', 'text', 'actions', 'signal_kind', 'signal_note', 'state', 'model', 'tokens_in', 'tokens_out', 'tokens_cached', 'ms', 'fixed'];

    protected $casts = ['actions' => 'array', 'state' => 'array', 'tokens_in' => 'int', 'tokens_out' => 'int', 'tokens_cached' => 'int', 'ms' => 'int', 'fixed' => 'bool', 'created_at' => 'datetime'];

    public function talk(): BelongsTo
    {
        return $this->belongsTo(MatyTalk::class, 'maty_talk_id');
    }
}
