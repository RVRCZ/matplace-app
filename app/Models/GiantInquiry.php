<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An inquiry for a giant statue (App\Domain\Tools\GiantInquiries): the cut file, who asked and how to reach them, and the offer once it is
 * sent – an ordinary farm order of that file, paid 60 % in advance and 40 % after the delivery.
 */
class GiantInquiry extends Model
{
    public const STATUS_NEW = 'new';

    public const STATUS_OFFERED = 'offered';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = ['token', 'model_file_id', 'user_id', 'anonymous_session_id', 'email', 'name', 'phone', 'note', 'material', 'locale', 'currency', 'calc_czk', 'status', 'farm_order_id', 'offered_at', 'offered_by'];

    protected $casts = ['calc_czk' => 'float', 'offered_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $i) {
            $i->token ??= Str::random(32);
        });
    }

    public function modelFile(): BelongsTo
    {
        return $this->belongsTo(ModelFile::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function anonymousSession(): BelongsTo
    {
        return $this->belongsTo(AnonymousSession::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(FarmOrder::class, 'farm_order_id');
    }
}
