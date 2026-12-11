<?php

namespace App\Console\Commands;

use App\Models\MatyMessage;
use App\Models\MatyTalk;
use Illuminate\Console\Command;

/**
 * `matplace:maty-prune`: the talks with Maty are kept for 90 days (docs/AN.md §30.6, the privacy text says the same);
 * older ones go with all their lines, every night. The digests made of them stay: they hold no talk, only findings.
 */
class MatyPrune extends Command
{
    public const DAYS = 90;

    protected $signature = 'matplace:maty-prune {--days= : keep this many days instead of 90}';

    protected $description = 'Delete the talks with Maty older than 90 days';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('days') ?: self::DAYS));
        $n = 0;
        MatyTalk::where('created_at', '<', now()->subDays($days))->select('id')->chunkById(500, function ($talks) use (&$n) {
            $ids = $talks->pluck('id');
            // the lines first: a database without enforced foreign keys would leave them behind
            MatyMessage::whereIn('maty_talk_id', $ids)->delete();
            $n += MatyTalk::whereIn('id', $ids)->delete();
        });
        $this->info("Deleted {$n} talks older than {$days} days.");

        return self::SUCCESS;
    }
}
