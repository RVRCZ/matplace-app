<?php

namespace App\Console\Commands;

use App\Domain\Maty\MatyDigester;
use App\Models\MatyDigest;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * `matplace:maty-digest`: the weekly digest of Maty's talks (docs/AN.md §30.6; every Monday at 6:00, or by hand with
 * --since). Reads the talks since the given day (seven days back when nothing is given), has the digest written by the
 * model of the kind `maty_digest`, keeps it in maty_digests and sends it to the staff. Under ten talks no model is called.
 */
class MatyDigestCommand extends Command
{
    protected $signature = 'matplace:maty-digest {--since= : the first day of the period (YYYY-MM-DD); seven days back when left out} {--no-mail : keep the digest without sending it}';

    protected $description = 'Write the digest of the talks with Maty for the staff';

    public function handle(MatyDigester $digester): int
    {
        try {
            $from = $this->option('since') ? Carbon::parse((string) $this->option('since'), 'Europe/Prague')->startOfDay() : now()->subDays(7);
        } catch (\Throwable) {
            $this->error('--since is not a date (YYYY-MM-DD).');

            return self::FAILURE;
        }
        $digest = $digester->run($from, now(), ! $this->option('no-mail'));
        $this->line(match ($digest->status) {
            MatyDigest::STATUS_FEW => sprintf('Málo rozhovorů (%d, je jich potřeba aspoň %d): model se nevolal.', $digest->talks, MatyDigester::MIN_TALKS),
            MatyDigest::STATUS_FAILED => 'The digest failed: '.$digest->error,
            default => sprintf('%d talks read, %d findings, %d things Maty missed, %.2f Kč.%s', $digest->talks, count((array) $digest->findings), count((array) $digest->missed), $digest->cost_czk, $digest->mailed_at ? ' Sent to the staff.' : ''),
        });

        return $digest->status === MatyDigest::STATUS_FAILED ? self::FAILURE : self::SUCCESS;
    }
}
