<?php

namespace App\Console\Commands;

use App\Domain\Maty\MatyCases;
use App\Engines\Ai\Assistant;
use Illuminate\Console\Command;

/**
 * `matplace:maty-cases`: the golden cases of Maty (tests/fixtures/maty/cases.json) asked to the live model, each answer
 * held against what its case expects (App\Domain\Maty\MatyCases::check), with the time and the tokens of every call
 * (docs/AN.md §30.7). The suite checks the checker and the file on the fake assistant; this is the check with the real
 * model, run by hand when the key is there: one call a case, a few crowns a run. It also says whether the prompt cache
 * was read from the second call on (usage.cache_read_input_tokens), which is what keeps a talk cheap.
 */
class MatyCasesCommand extends Command
{
    protected $signature = 'matplace:maty-cases {--only= : codes of the cases to run, comma separated} {--locale= : only the cases of this language} {--currency=CZK : the currency the knowledge is written in}';

    protected $description = 'Run the golden cases of Maty through the live assistant';

    public function handle(Assistant $assistant, MatyCases $cases): int
    {
        if (! $assistant->available()) {
            $this->error('The assistant is not configured (ANTHROPIC_API_KEY); the suite checks the cases on the fake one instead.');

            return self::FAILURE;
        }
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))));
        $currency = (string) $this->option('currency');
        $rows = [];
        $agree = 0;
        $n = 0;
        $cached = 0;
        $calls = 0;
        foreach (MatyCases::all() as $case) {
            if (($only && ! in_array($case['code'], $only, true)) || ($this->option('locale') && $case['locale'] !== $this->option('locale'))) {
                continue;
            }
            $n++;
            try {
                $got = $cases->ask($case, $currency);
                $bad = MatyCases::check($case, $got['say'], $got['actions'], $got['proposed'], $currency);
            } catch (\Throwable $e) {
                $got = ['say' => '', 'actions' => [], 'usage' => [], 'ms' => 0, 'fixed' => false];
                $bad = ['ERROR '.mb_substr($e->getMessage(), 0, 80)];
            }
            if (! $got['fixed']) {
                $calls++;
                $cached += $calls > 1 && (int) ($got['usage']['cache_read_input_tokens'] ?? 0) > 0 ? 1 : 0;
            }
            $agree += $bad ? 0 : 1;
            $usage = $got['usage'];
            $rows[] = [$case['code'], $case['locale'], mb_substr(MatyCases::text($case) ?: '(empty)', 0, 34), mb_substr($got['say'], 0, 90), implode(', ', array_column($got['actions'], 'type')),
                $bad ? 'DIFF: '.implode('; ', $bad) : 'ok', $got['ms'],
                $usage ? ((int) ($usage['input_tokens'] ?? 0)).'/'.((int) ($usage['output_tokens'] ?? 0)).' c'.((int) ($usage['cache_read_input_tokens'] ?? 0)) : '-'];
        }
        $this->table(['case', 'lang', 'words', 'answer', 'buttons', '', 'ms', 'tokens in/out cached'], $rows);
        $this->info(sprintf('%d of %d as expected', $agree, $n));
        if ($calls > 1) {
            $this->line(sprintf('The prompt cache was read in %d of the %d calls after the first.%s', $cached, $calls - 1, $cached === 0 ? ' NOTHING was read from the cache: look for what changes in the system prompt between calls.' : ''));
        }

        return $agree === $n ? self::SUCCESS : self::FAILURE;
    }
}
