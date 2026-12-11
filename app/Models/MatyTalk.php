<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One talk of a visitor with Maty (App\Domain\Maty\MatyTalks, docs/AN.md §30): begun on the pet statue page or on the page of
 * its order, carried from the first to the second by its token. At most MatyTalks::MAX_MESSAGES messages of the visitor.
 */
class MatyTalk extends Model
{
    public const STATUS_OPEN = 'open';

    /** The visitor has written as many messages as one talk takes. */
    public const STATUS_FULL = 'full';

    public const PAGE_PET = 'pet';

    public const PAGE_ORDER = 'order';

    public const PAGES = [self::PAGE_PET, self::PAGE_ORDER];

    protected $fillable = ['token', 'anonymous_session_id', 'user_id', 'farm_order_id', 'locale', 'page', 'source', 'utm', 'status', 'messages', 'cost_czk', 'staff', 'last_message_at'];

    protected $casts = ['anonymous_session_id' => 'int', 'user_id' => 'int', 'farm_order_id' => 'int', 'utm' => 'array', 'messages' => 'int', 'cost_czk' => 'float', 'staff' => 'bool', 'last_message_at' => 'datetime'];

    public function getRouteKeyName(): string
    {
        return 'token';
    }

    public function lines(): HasMany
    {
        return $this->hasMany(MatyMessage::class)->orderBy('id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(FarmOrder::class, 'farm_order_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
