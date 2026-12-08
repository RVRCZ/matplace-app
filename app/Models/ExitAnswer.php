<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer to "why are you leaving?" (App\Http\Controllers\Api\ExitController, resources/js/calc/exit_survey.ts):
 * a reason of self::REASONS and the visitor's own words, with the page and the last step they made there.
 */
class ExitAnswer extends Model
{
    /** reason => what the admin reads (the visitor's own words are in lang/<locale>/exit.php). */
    public const REASONS = [
        'price' => 'cena je vysoká',
        'look' => 'model nevypadá podle představ',
        'slow' => 'trvá to dlouho',
        'unclear' => 'neví, jak pokračovat',
        'delivery' => 'doprava nebo termín nevyhovuje',
        'trust' => 'nevěří platbě nebo nás nezná',
        'broken' => 'něco nefunguje',
        'looking' => 'jen se rozhlíží',
        'later' => 'vrátí se později',
        'other' => 'něco jiného',
        // the question on the order page (partials/order_question, Roman 8 Dec 2026)
        'color' => 'barva nesedí',
        'trying' => 'jen to zkouší',
        self::CLOSED => 'zavřel otázku bez odpovědi',
    ];

    /** The question on the order page closed without an answer: kept so it is not asked again on that order, never counted as a reason. */
    public const CLOSED = 'closed';

    /** What is offered where, in this order (the page of an order, any other page). */
    public const ON_ORDER = ['price', 'delivery', 'trust', 'look', 'unclear', 'broken', 'later', 'other'];

    public const ON_TOOL = ['look', 'price', 'slow', 'unclear', 'broken', 'looking', 'later', 'other'];

    /**
     * "Co vás zastavilo?" under the price of an unpaid order (partials/order_question.blade.php, order_question.ts; Roman 8 Dec 2026):
     * a bar in the page 25 s after the price, one tap, once per order. Its own switch (features.order_question).
     */
    public const ON_ORDER_QUESTION = ['price', 'delivery', 'color', 'trying', 'other'];

    public const TRIGGER_QUESTION = 'question';

    public const TRIGGERS = ['mouse', 'return', 'idle', self::TRIGGER_QUESTION];

    /** Whether the order's question was answered or closed already (anywhere: another device, another browser). */
    public static function questionDone(FarmOrder $order): bool
    {
        return self::where('farm_order_id', $order->id)->where('trigger', self::TRIGGER_QUESTION)->exists();
    }

    protected $fillable = ['ref', 'anonymous_session_id', 'user_id', 'farm_order_id', 'page', 'step', 'trigger', 'ms', 'reason', 'text', 'locale'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(FarmOrder::class, 'farm_order_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
