<?php

namespace App\Engines\Scad;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * OpenSCAD on this machine (`openscad -o out.stl -D key=value script.scad`, 2021.01 from Ubuntu's own package). The script
 * runs in a fresh empty directory under storage/app/scad/ with a time limit; the directory goes after the run, the STL
 * is moved to where the caller asked. The script has no statement that could reach the internet (ScadDesigner has
 * refused the ones that read files).
 */
final class OpenScadRenderer implements ScadRenderer
{
    private ?bool $found = null;

    /** @param  array{bin?: string, timeout?: int, work_dir?: string}  $config */
    public function __construct(private readonly array $config) {}

    public function available(): bool
    {
        if ($this->found === null) {
            $bin = (string) ($this->config['bin'] ?? 'openscad');
            $this->found = $bin !== '' && (is_file($bin) || (new ExecutableFinder)->find($bin) !== null);
        }

        return $this->found;
    }

    public function render(string $script, array $values, string $outStl): ScadResult
    {
        $started = microtime(true);
        $dir = (string) ($this->config['work_dir'] ?? storage_path('app/scad')).'/'.Str::uuid();
        File::ensureDirectoryExists($dir);
        try {
            file_put_contents($dir.'/script.scad', $script);
            $cmd = [(string) ($this->config['bin'] ?? 'openscad'), '-o', $dir.'/out.stl', '--export-format', 'binstl'];
            foreach ($values as $key => $value) {
                // numbers only, written the way OpenSCAD reads them whatever the server's locale is
                $cmd[] = '-D';
                $cmd[] = $key.'='.rtrim(rtrim(sprintf('%.6F', (float) $value), '0'), '.');
            }
            $cmd[] = $dir.'/script.scad';
            $limit = (int) ($this->config['timeout'] ?? 120);
            // HOME in the empty directory: the program wants a place for its font cache and the web user has none
            $process = new Process($cmd, $dir, ['HOME' => $dir, 'QT_QPA_PLATFORM' => 'offscreen'], null, (float) $limit);
            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                return new ScadResult(false, 'The render took longer than '.$limit.' seconds.', [], microtime(true) - $started, true);
            }
            $text = $process->getErrorOutput().$process->getOutput();
            $echoes = array_values(array_filter(array_map('trim', explode("\n", $text)), fn ($l) => str_starts_with($l, 'ECHO:')));
            $ok = $process->isSuccessful() && is_file($dir.'/out.stl') && filesize($dir.'/out.stl') > 0;
            if ($ok && ! @rename($dir.'/out.stl', $outStl)) {
                $ok = @copy($dir.'/out.stl', $outStl);
            }

            return new ScadResult($ok, mb_substr($text, -4000), array_slice($echoes, 0, 20), microtime(true) - $started);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
