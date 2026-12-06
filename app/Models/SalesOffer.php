<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An offer of a field salesperson (App\Domain\Sales\SalesOffers, docs/W.md section 17): a 3D model of a municipality, the price it was
 * sent with, the recipient, the state the salesperson keeps and the recipient's own answer from the public page.
 */
class SalesOffer extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    public const STATUS_INTERESTED = 'interested';

    public const STATUS_CONSIDERING = 'considering';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_ORDERED = 'ordered';

    /** every state, in the order the lists show them (the column holds 24 characters, the longest is 11) */
    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_SENT, self::STATUS_INTERESTED, self::STATUS_CONSIDERING, self::STATUS_DECLINED, self::STATUS_ORDERED];

    /** the states a salesperson sets by one tap once the offer has gone out */
    public const SETTABLE = [self::STATUS_SENT, self::STATUS_INTERESTED, self::STATUS_CONSIDERING, self::STATUS_DECLINED, self::STATUS_ORDERED];

    protected $fillable = ['token', 'user_id', 'status', 'place_name', 'lat', 'lon', 'params', 'area', 'tiles', 'plate_mm', 'side_m', 'frame', 'label', 'model_file_id',
        'municipality', 'contact_name', 'contact_role', 'email', 'phone', 'message', 'note', 'next_step_on', 'price', 'price_net', 'price_gross', 'currency', 'valid_until', 'locale',
        'sent_at', 'last_sent_at', 'sent_count', 'response', 'responded_at', 'response_message', 'invoice', 'handled_at'];

    protected $casts = [
        'params' => 'array', 'price' => 'array', 'invoice' => 'array', 'lat' => 'float', 'lon' => 'float', 'frame' => 'bool', 'label' => 'bool',
        'price_net' => 'float', 'price_gross' => 'float', 'tiles' => 'int', 'plate_mm' => 'int', 'side_m' => 'int', 'sent_count' => 'int',
        'next_step_on' => 'date', 'valid_until' => 'date', 'sent_at' => 'datetime', 'last_sent_at' => 'datetime', 'responded_at' => 'datetime', 'handled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $o) {
            $o->token ??= Str::random(48);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function modelFile(): BelongsTo
    {
        return $this->belongsTo(ModelFile::class);
    }

    /** The recipient said "Máme zájem" and the office has not dealt with it yet. */
    public function waiting(): bool
    {
        return $this->status === self::STATUS_INTERESTED && $this->handled_at === null;
    }

    /** The validity has run out (the day itself still counts). */
    public function expired(): bool
    {
        return $this->valid_until !== null && $this->valid_until->endOfDay()->isPast();
    }

    public function publicUrl(): string
    {
        return route('sales.public', $this->token);
    }
}
