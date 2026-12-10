<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A demand seen outside our own pages and the offer made of it (docs/AY.md): a post in a Facebook group that came as a
 * notification e-mail, or words the operator pasted in. Round 1 is a dry run: the offer is read and rated here, nothing
 * is sent to the person who asked.
 */
class Demand extends Model
{
    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_MAIL = 'mail';

    public const STATUS_NEW = 'new';

    public const STATUS_OFFERED = 'offered';

    /** Read and found to be no demand (somebody offering, selling, showing a print): no offer is made. */
    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [self::STATUS_NEW, self::STATUS_OFFERED, self::STATUS_SKIPPED, self::STATUS_FAILED];

    /** What the operator says of an offer, with the words of the admin's buttons. */
    public const VERDICTS = [
        'good' => 'Dobré, poslal bych',
        'tool' => 'Špatný nástroj nebo nastavení',
        'price' => 'Špatná cena',
        'cannot' => 'Tohle neumíme',
        'not_demand' => 'Není to poptávka',
    ];

    /** Where a demand's photo lives on the local disk. */
    public const DIR = 'demands';

    protected $fillable = [
        'source', 'source_ref', 'source_url', 'group_name', 'author', 'raw', 'wish', 'photo_path', 'status', 'is_demand', 'read',
        'route', 'tool_key', 'params', 'decision', 'confidence', 'price', 'offer_url', 'intake_id', 'reply', 'note',
        'verdict', 'verdict_note', 'rated_by', 'rated_at', 'runs', 'history', 'error', 'cost_czk', 'duration_ms',
        'received_at', 'offered_at', 'alerted_at',
    ];

    protected $casts = [
        'is_demand' => 'bool', 'read' => 'array', 'params' => 'array', 'decision' => 'array', 'price' => 'array', 'history' => 'array',
        'confidence' => 'float', 'cost_czk' => 'float', 'runs' => 'int', 'duration_ms' => 'int',
        'rated_at' => 'datetime', 'received_at' => 'datetime', 'offered_at' => 'datetime', 'alerted_at' => 'datetime',
    ];

    public function intake(): BelongsTo
    {
        return $this->belongsTo(Intake::class);
    }

    public function ratedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rated_by');
    }

    /** The words the offer is made from: the wish read out of the post, else what came in. */
    public function words(): string
    {
        return trim((string) ($this->wish ?: $this->raw));
    }

    /** The price as one line for a person: "490 Kč", "od 490 Kč", "2 × 490 Kč = 980 Kč"; empty when there is none. */
    public function priceLine(): string
    {
        return (string) ($this->price['line'] ?? '');
    }
}
