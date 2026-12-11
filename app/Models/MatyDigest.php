<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * "Tips from Maty": what a week of her talks says should change on the page (matplace:maty-digest, App\Domain\Maty\MatyDigester,
 * docs/AN.md §30.6). Proposals for the owner; the digest itself changes nothing.
 */
class MatyDigest extends Model
{
    public const STATUS_DONE = 'done';

    /** Fewer talks than the model is asked about: the numbers are kept, no findings. */
    public const STATUS_FEW = 'few';

    public const STATUS_FAILED = 'failed';

    protected $fillable = ['period_from', 'period_to', 'talks', 'status', 'numbers', 'findings', 'missed', 'model', 'cost_czk', 'error', 'mailed_at'];

    protected $casts = ['period_from' => 'datetime', 'period_to' => 'datetime', 'talks' => 'int', 'numbers' => 'array', 'findings' => 'array', 'missed' => 'array', 'cost_czk' => 'float', 'mailed_at' => 'datetime'];
}
