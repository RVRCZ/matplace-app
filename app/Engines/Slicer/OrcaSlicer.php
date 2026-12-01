<?php

namespace App\Engines\Slicer;

use App\Engines\Contracts\Slicer;
use App\Engines\DTO\Dimensions;
use App\Engines\DTO\SliceParams;
use App\Engines\DTO\SliceResult;
use App\Engines\Exceptions\PathConflictException;
use App\Engines\Exceptions\SlicerException;
use App\Engines\Mesh\MeshDecimator;
use App\Engines\Mesh\StlFile;
use App\Support\RunGuard;
use App\Support\Stopwatch;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Headless OrcaSlicer CLI (AppImage, xvfb). Ported from the legacy SlicerService and generalised:
 * one machine profile, filament profile per material, process profile per quality.
 *
 * Expects STL input (other formats are converted earlier in the pipeline). Scale is applied by
 * rewriting the STL, because the CLI has no reliable --scale across versions.
 */
final class OrcaSlicer implements Slicer
{
    /** Process keys an override may give as one value where the profile keeps a list, one per extruder. */
    private const PER_EXTRUDER = ['outer_wall_speed'];

    public function __construct(private readonly array $config) {}

    public function name(): string
    {
        return 'orca';
    }

    public function supportedFormats(): array
    {
        return ['stl'];
    }

    public function slice(string $meshPath, SliceParams $params): SliceResult
    {
        $bin = $this->binFor($params->profiles['machine'] ?? null, $params->slicer);
        $this->assertAvailable($bin);
        $work = $this->workDir('job');
        $clock = (new Stopwatch)->note('orca', $this->slicerFor($params->profiles['machine'] ?? null, $params->slicer));
        try {
            $mesh = $clock->measure('mesh', fn () => $this->prepareMesh($meshPath, $params, $work, $clock));
            $placed = null;
            $machine = $this->patched($this->profileFile($params->profiles['machine'] ?? null) ?? $this->config['profiles'].'/'.$this->config['machine'], $params->overrides['machine'] ?? [], $work.'/machine.json');
            // a farm printer pairs its own machine profile with the shared process/filament profiles (written for the
            // Kobra S1): the pairing is deliberate, so the presets are declared compatible or the CLI refuses them (-17)
            $pairing = $params->profiles ? ['compatible_printers' => [(string) (json_decode((string) File::get($machine), true)['name'] ?? '')], 'compatible_printers_condition' => ''] : [];
            $filamentName = $this->machineVariant($params->profiles['filament'] ?? null, $params->profiles['machine'] ?? null);
            $filament = $this->patched($this->profileFile($filamentName) ?? $this->profile('filaments', $params->materialCode, 'material'), ($params->overrides['filament'] ?? []) + $pairing, $work.'/filament.json');
            // a plate of several filaments: a profile per filament (its own kind and temperatures), the 3MF says which part
            // takes which; the project is sliced where it stands (--arrange 0), the mesh given is the whole plate for its size
            if ($params->filaments && $params->project) {
                $files = [];
                $colours = self::filamentColours($params->filaments);
                foreach (array_values($params->filaments) as $i => $f) {
                    $name = $this->machineVariant((string) ($f['profile'] ?? ''), $params->profiles['machine'] ?? null);
                    $files[] = $this->patched($this->profileFile($name) ?? $filament, ['filament_colour' => [$colours[$i]]] + ((array) ($f['overrides'] ?? [])) + $pairing, $work.'/filament_'.($i + 1).'.json');
                }
                $filament = implode(';', $files);
            }
            $process = $this->profileFile($params->profiles['process'] ?? null) ?? $this->profile('processes', $params->quality, 'quality');
            // we put the model in the middle of the bed ourselves: the slicer's own arranging turns it as it likes
            // (Baby Turtle, 27 Sep 2026: by 90°), and then neither the preview of supports nor our plate layout fits
            if (! $params->project && ($bed = $this->bedOf($machine))) {
                $size = $clock->measure('mesh', fn () => StlFile::place($mesh, $work.'/placed.stl', 1.0, $bed['cx'], $bed['cy']));
                if ($size[0] <= $bed['x'] && $size[1] <= $bed['y']) {
                    $placed = $work.'/placed.stl';
                }
            }
            if ($params->project) {
                $placed = $params->project;
            }

            $attempt = function (bool $supports) use ($work, $mesh, $placed, $params, $filament, $process, $machine, $pairing, $clock, $bin): array {
                $proc = json_decode((string) File::get($process), true) ?: [];
                if ($params->vaseMode) {
                    $proc['spiral_mode'] = '1';
                    $proc['sparse_infill_density'] = '0%';
                    $proc['wall_loops'] = '1';
                    $proc['top_shell_layers'] = '0';
                } else {
                    $proc['spiral_mode'] = '0';
                    $proc['sparse_infill_density'] = $params->infillPercent.'%';
                }
                $proc['enable_support'] = $supports ? '1' : '0';
                if ($supports && $params->treeSupports) {
                    $proc['support_type'] = 'tree(auto)';
                    $proc['support_style'] = 'default';
                }
                // the printer's own process settings win over everything above (farm: supports on auto, no prime tower…)
                foreach (($params->overrides['process'] ?? []) + $pairing as $k => $v) {
                    // a profile that keeps the speed per extruder (the Core One's lists) gets the one value for each of them.
                    // Only for the keys named here: the overrides written so far went in as they are and slice fine
                    $proc[$k] = in_array($k, self::PER_EXTRUDER, true) && is_array($proc[$k] ?? null) && ! is_array($v) ? array_fill(0, max(1, count($proc[$k])), (string) $v) : $v;
                }
                $tag = $supports ? 'sup' : 'std';
                $procFile = $work.'/process_'.$tag.'.json';
                File::put($procFile, json_encode($proc));
                $out = $work.'/out_'.$tag;
                File::ensureDirectoryExists($out);

                // the stable 2.5.0 writes next to nothing into its log unless told (2.4 and the 2.5 alpha wrote it all): the
                // reason of a failure, the path conflict between copies and "need to slice 1" are read from there (logOf)
                $debug = (int) ($this->config['debug'] ?? 3);
                $cmd = array_merge($this->prefix(), [$bin], $debug > 0 ? ['--debug', (string) $debug] : [], [
                    '--datadir', $work.'/data',
                    '--arrange', $placed ? '0' : '1',
                    '--load-settings', $machine.';'.$procFile,
                    '--load-filaments', $filament,
                    '--slice', '0',
                    '--outputdir', $out,
                    $placed ?? $mesh,
                ]);
                $slot = $this->slot($clock);
                try {
                    // a farm order's run that was overtaken is stopped here, with the slicer killed (RunGuard, docs/AL.md §22)
                    $result = RunGuard::run(Process::path($work)->env(['HOME' => $work, 'TMPDIR' => $work])
                        ->timeout((int) ($params->timeout ?? $this->config['timeout'])), $cmd);
                } finally {
                    if ($slot) {
                        flock($slot, LOCK_UN);
                        fclose($slot);
                    }
                }
                // the CLI says next to nothing on the console: the reasons are in its log in the working directory (00000.log)
                $log = $this->logOf($work, $clock);
                // its verdict comes last, so the tail of `raw` (what a failure reports) always holds it: the exit line of the
                // console ("run found error, return -17") and result.json of the output directory (error_string, return_code).
                // Order 605 (1 Dec 2026) failed with a tail of nothing but the log's routine last lines
                $verdict = trim($result->output().$result->errorOutput());
                $json = is_file($out.'/result.json') ? json_decode((string) file_get_contents($out.'/result.json'), true) : null;
                if (is_array($json) && ! empty($json['error_string']) && $json['error_string'] !== 'Success.') {
                    $verdict .= ' | '.$json['error_string'].' (return '.($json['return_code'] ?? '?').')';
                }

                return ['gcodes' => File::glob($out.'/*.gcode'), 'raw' => $log."\n".$verdict];
            };

            $forced = ($params->overrides['process']['enable_support'] ?? null) === '1';
            $wantSupports = $forced || ($params->supports ?? false);
            $r = $clock->measure('slice1', fn () => $attempt($wantSupports));
            $autoSupports = false;
            $raws = [$r['raw']];
            if (! $r['gcodes'] && $params->supports === null && ! $params->vaseMode) {
                // what the slicer said to the run without supports: the data for deciding on supports up front
                $clock->note('double', true)->note('slice1_error', mb_substr(trim($r['raw']), -300));
                $r2 = $clock->measure('slice2', fn () => $attempt(true));
                $raws[] = $r2['raw'];
                if ($r2['gcodes']) {
                    $r = $r2;
                    $autoSupports = true;
                }
            }
            if (! $r['gcodes']) {
                if (self::pathConflict(implode("\n", $raws))) {
                    // the paths of two objects cross (the supports of one instance reach into another): the caller may glue them into one
                    throw new PathConflictException('Slice failed (no gcode): gcode path conflicts between the objects of the plate: '.mb_substr(end($raws), -600));
                }
                throw new SlicerException('Slice failed (no gcode): '.mb_substr($r['raw'], -600));
            }

            $gcodePath = $r['gcodes'][0];
            $parseStart = hrtime(true);
            $stats = GcodeStats::fromFile($gcodePath);
            $grams = $stats['grams'];
            $minutes = $stats['minutes'];
            // the filaments something prints from: a tool changer's list carries placeholders for the tools between them
            // (PrepareFarmOrder::withPlaceholders), Orca lists them in the header with 0.00 (docs/AM.md §12j)
            $used = count(array_filter($params->filaments, fn ($f) => empty($f['placeholder'])));
            if ($used > 1 && count($stats['filament_grams']) < $used) {
                // the slicer put every part on one filament: the plate would print in one colour, not what was ordered
                throw new SlicerException('The slicer did not keep the filaments apart: '.count($stats['filament_grams']).' of '.$used.' in the header.');
            }
            if ($grams === null) {
                throw new SlicerException('Could not parse filament grams from gcode.');
            }

            $mb = round(filesize($gcodePath) / 1048576, 1);
            // an estimate needs the numbers only: its G-code goes with the work directory instead of filling the disk
            $keep = null;
            if ($params->keepGcode) {
                $keep = $this->config['work_dir'].'/gcode/'.Str::uuid().'.gcode';
                File::ensureDirectoryExists(dirname($keep));
                File::move($gcodePath, $keep);
            }

            $meters = $stats['meters'];
            $byMode = $stats['minutes_by_mode'];
            $layers = $stats['layers'];
            $supportsUsed = $forced ? $stats['has_supports'] : ($wantSupports || $autoSupports);
            $clock->add('parse', (hrtime(true) - $parseStart) / 1e9)->note('gcode_mb', $mb);

            $dims = $clock->measure('mesh', fn () => StlFile::stats($mesh)->bbox);
            $warnings = [];
            if ($autoSupports) {
                $warnings[] = 'supports_added';
            }

            return new SliceResult(
                grams: $grams,
                minutes: $minutes ?? 1,
                dims: $dims,
                // supports switched on for the whole farm are "auto": they count only when the slicer really built some
                supportsUsed: $supportsUsed,
                gcodePath: $keep,
                warnings: $warnings,
                raw: ['engine' => 'orca', 'slicer' => $this->slicerFor($params->profiles['machine'] ?? null, $params->slicer), 'tree_supports' => ($wantSupports || $autoSupports) && $params->treeSupports, 'filament' => implode(';', array_map('basename', explode(';', $filament))), 'process' => basename($process), 'machine' => basename($machine)],
                meters: $meters,
                minutesByMode: $byMode,
                layers: $layers,
                timings: $clock->toArray(),
                filamentGrams: $stats['filament_grams'],
                changes: $stats['changes'],
            );
        } finally {
            File::deleteDirectory($work);
        }
    }

    public function measure(string $meshPath): Dimensions
    {
        return StlFile::stats($meshPath)->bbox;
    }

    /** Does the slicer's output say the paths of two objects crossed (its CLI_GCODE_PATH_CONFLICTS)? */
    public static function pathConflict(string $raw): bool
    {
        return stripos($raw, 'gcode path conflicts found') !== false || stripos($raw, 'slicing result conflict') !== false;
    }

    /**
     * The tail of the CLI's own log (00000.log in the working directory; up to 8 KB), plus what it says about the objects
     * of a project ("total object counts 4 in current print, need to slice 1": the instances share one slice, docs/AL.md
     * §11.10) in the timings. Empty when there is no log.
     */
    private function logOf(string $work, Stopwatch $clock): string
    {
        $path = $work.'/00000.log';
        if (! is_file($path) || ! ($size = filesize($path))) {
            return '';
        }
        $text = $size <= 32 * 1048576 ? (string) file_get_contents($path) : '';
        if ($text === '') {
            $fh = fopen($path, 'rb');
            fseek($fh, -min($size, 8192), SEEK_END);
            $tail = (string) fread($fh, 8192);
            fclose($fh);

            return "\n".$tail;
        }
        if (preg_match_all('/total object counts (\d+) in current print, need to slice (\d+)/', $text, $m) && $m[1]) {
            $clock->note('orca_objects', (int) end($m[1]))->note('orca_sliced', (int) end($m[2]));
        }
        $tail = substr($text, -8192);
        // the marks the caller reads may lie above the tail
        if (self::pathConflict($text) && ! self::pathConflict($tail)) {
            $tail = "gcode path conflicts found (see the log above)\n".$tail;
        }

        return "\n".$tail;
    }

    private function prepareMesh(string $meshPath, SliceParams $params, string $work, ?Stopwatch $clock = null): string
    {
        // a mesh of millions of triangles is thinned first (MeshDecimator, docs/AL.md §10.11): the slicer and the scaling
        // below work on the thinned copy, the file given stays as it is
        $decimator = app(MeshDecimator::class);
        // a project is sliced as it is (its parts were thinned when it was written): the mesh beside it only gives the size;
        // the farm's plates come thinned piece by piece or deliberately not at all (SliceParams::thinMesh, docs/AL.md §11.9)
        if (! $params->project && $params->thinMesh && $decimator->wants($meshPath)) {
            $thin = $work.'/thin.stl';
            // the limits follow the layer of this slice: the farm names it in its process overrides, the calculator's
            // quality has the one of its process profile (config pricing.rough.quality_layer_mm, the same ladder)
            $layer = (float) ($params->overrides['process']['layer_height'] ?? config('pricing.rough.quality_layer_mm.'.$params->quality) ?? 0.2);
            $r = $decimator->decimate($meshPath, $thin, $layer > 0 ? $layer : null);
            $clock?->note('decimate_s', $r['seconds'])->note('triangles_in', $r['before'])->note('triangles_sliced', $r['after'] ?? $r['before'])->note('decimate_limits', $r['limits'] ?? null)->note('decimate_budget_s', $r['budget_s'] ?? null);
            if (! empty($r['cached'])) {
                $clock?->note('decimate_cached', true);
            }
            if ($r['applied']) {
                $clock?->note('decimate_deviation_mm', $r['deviation_mm'])->note('decimate_peak_mm', $r['peak_mm'] ?? null);
                $meshPath = $thin;
            } else {
                $clock?->note('decimate_skipped', $r['reason']);
            }
        }
        if (abs($params->scale - 1.0) < 1e-6) {
            return $meshPath;
        }
        $scaled = $work.'/scaled.stl';
        StlFile::scale($meshPath, $scaled, $params->scale);

        return $scaled;
    }

    private function profile(string $group, string $key, string $what): string
    {
        $file = $this->config[$group][$key] ?? null;
        if (! $file) {
            throw new SlicerException("No slicer profile for {$what} '{$key}'.");
        }
        $path = $this->config['profiles'].'/'.$file;
        if (! is_file($path)) {
            throw new SlicerException("Slicer profile missing: {$path}");
        }

        return $path;
    }

    /** A profile named by a farm printer/material row: uploaded profiles first, then the ones shipped with the app. */
    private function profileFile(?string $name): ?string
    {
        if (! $name) {
            return null;
        }
        $name = basename($name);   // a row can never point outside the profile directories
        foreach ([config('farm.profiles_dir'), $this->config['profiles']] as $dir) {
            if ($dir && is_file($dir.'/'.$name)) {
                return $dir.'/'.$name;
            }
        }
        throw new SlicerException("Slicer profile missing: {$name}");
    }

    /**
     * One colour per filament of a plate, `#RRGGBB`, no two alike: the spool's own where known, a palette otherwise.
     * Orca sizes its colour vector by what the profiles say and reads it for every filament a part uses: the farm's
     * profiles carry no `filament_colour`, so the vector stayed one long and the second filament read past its end
     * (2.4.0-beta: a segfault on the server, an access violation on Windows, 19 Oct 2026). Two filaments of one
     * colour make Orca drop the prime tower ("only 1 filament colour"), so a twin is nudged a shade.
     *
     * @param  list<array{colour?: ?string}>  $filaments
     * @return list<string>
     */
    public static function filamentColours(array $filaments): array
    {
        $palette = ['#F2754E', '#2E86DE', '#27AE60', '#F1C40F', '#8E44AD', '#E84393'];
        $out = [];
        foreach (array_values($filaments) as $i => $f) {
            $hex = strtoupper(ltrim(trim((string) ($f['colour'] ?? '')), '#'));
            if (strlen($hex) === 3) {
                $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
            }
            $colour = preg_match('/^[0-9A-F]{6}$/', $hex) ? '#'.$hex : $palette[$i % count($palette)];
            while (in_array($colour, $out, true)) {
                $colour = sprintf('#%06X', (hexdec(substr($colour, 1)) + 0x010101) & 0xFFFFFF);
            }
            $out[] = $colour;
        }

        return $out;
    }

    /**
     * The machine's own flavour of a shared filament profile: machine_kobra3max.json + filament_pla.json →
     * filament_pla_kobra3max.json when it exists (flow, pressure advance, cooling differ between machines),
     * else the shared profile itself.
     */
    private function machineVariant(?string $filament, ?string $machine): ?string
    {
        if (! $filament || ! $machine || ! preg_match('/^machine_(\w+)\.json$/', basename($machine), $m)) {
            return $filament;
        }
        $variant = preg_replace('/\.json$/', '_'.$m[1].'.json', basename($filament));
        foreach ([config('farm.profiles_dir'), $this->config['profiles']] as $dir) {
            if ($dir && is_file($dir.'/'.$variant)) {
                return $variant;
            }
        }

        return $filament;
    }

    /** Copy of a profile with settings replaced; the profile itself when there is nothing to replace. */
    private function patched(string $profile, array $overrides, string $target): string
    {
        if (! $overrides) {
            return $profile;
        }
        $json = json_decode((string) File::get($profile), true) ?: [];
        File::put($target, json_encode(array_merge($json, $overrides)));

        return $target;
    }

    /**
     * The printable rectangle of a machine profile: its size and its middle in printer coordinates.
     *
     * @return array{x:float,y:float,cx:float,cy:float}|null null when the profile does not say (inherited presets)
     */
    private function bedOf(string $machineFile): ?array
    {
        $area = json_decode((string) File::get($machineFile), true)['printable_area'] ?? null;
        if (! is_array($area) || count($area) < 3) {
            return null;
        }
        $xs = $ys = [];
        foreach ($area as $point) {
            if (! preg_match('/^\s*(-?[\d.]+)\s*x\s*(-?[\d.]+)\s*$/', (string) $point, $m)) {
                return null;
            }
            $xs[] = (float) $m[1];
            $ys[] = (float) $m[2];
        }
        $x = max($xs) - min($xs);
        $y = max($ys) - min($ys);

        return $x > 0 && $y > 0 ? ['x' => $x, 'y' => $y, 'cx' => (min($xs) + max($xs)) / 2, 'cy' => (min($ys) + max($ys)) / 2] : null;
    }

    /**
     * At most ORCA_PARALLEL slicers at once (0 = no limit): every slicer spreads over all cores, so three at once on
     * four cores may finish no sooner than one after another. A free slot is a lock on a file; it is released with
     * the process even when the worker is killed. The wait is part of the timings (orca_wait_s).
     *
     * @return resource|null the held lock
     */
    private function slot(Stopwatch $clock)
    {
        $n = (int) ($this->config['parallel'] ?? 0);
        if ($n <= 0) {
            return null;
        }
        $dir = rtrim($this->config['work_dir'], '/');
        File::ensureDirectoryExists($dir);
        $start = hrtime(true);
        $deadline = microtime(true) + (int) $this->config['timeout'];
        do {
            for ($i = 1; $i <= $n; $i++) {
                $fh = fopen($dir.'/.orca-slot-'.$i, 'c');
                if ($fh && flock($fh, LOCK_EX | LOCK_NB)) {
                    $clock->add('orca_wait', (hrtime(true) - $start) / 1e9);

                    return $fh;
                }
                $fh && fclose($fh);
            }
            usleep(250000);
        } while (microtime(true) < $deadline);
        throw new SlicerException('No free slicer slot within '.$this->config['timeout'].' s.');
    }

    private function prefix(): array
    {
        return $this->config['xvfb'] ? ['xvfb-run', '-a'] : [];
    }

    private function workDir(string $tag): string
    {
        $dir = rtrim($this->config['work_dir'], '/').'/'.$tag.'_'.Str::random(12);
        File::ensureDirectoryExists($dir.'/data');

        return $dir;
    }

    private function assertAvailable(string $bin): void
    {
        if (! is_file($bin)) {
            throw new SlicerException('OrcaSlicer binary not found: '.$bin);
        }
    }

    /**
     * The slicer binary for a machine profile: a tool changer takes `bin_toolchanger` when it is set (Orca 2.5 reads the
     * INDX profiles, Orca 2.4 crashes on them, docs/AM.md §12e); every other machine and the calculator take the version
     * asked for (`$slicer`, a trial order) or the configured one (`slicer`, ORCA_SLICER, docs/AL.md §22): `bin` itself
     * when that is its version (`bin_version`) or nothing is asked, else the version's binary out of `bins`, and `bin`
     * again when that version has no binary here.
     */
    public function binFor(?string $machineProfile, ?string $slicer = null): string
    {
        $other = (string) ($this->config['bin_toolchanger'] ?? '');
        if ($other !== '' && self::isToolChangerProfile($machineProfile)) {
            return $other;
        }
        $version = $this->versionAsked($slicer);
        $bin = $version === (string) ($this->config['bin_version'] ?? '') ? '' : (string) ($this->config['bins'][$version] ?? '');

        return $bin !== '' ? $bin : (string) $this->config['bin'];
    }

    /**
     * What the slice is recorded with (timings `orca`, slice_result.raw.slicer): the version whose binary runs ("2.5",
     * "2.4"), or "toolchanger" for a tool changer's own binary.
     */
    public function slicerFor(?string $machineProfile, ?string $slicer = null): string
    {
        if ((string) ($this->config['bin_toolchanger'] ?? '') !== '' && self::isToolChangerProfile($machineProfile)) {
            return 'toolchanger';
        }
        $version = $this->versionAsked($slicer);
        $own = (string) ($this->config['bin_version'] ?? '');
        if ($version === '' || $version === $own || (string) ($this->config['bins'][$version] ?? '') !== '') {
            return $version !== '' ? $version : ($own !== '' ? $own : 'default');
        }
        // a switch to a version nobody installed must not pass for the switch having happened
        Log::warning('OrcaSlicer: no binary for the version asked for, the usual one runs', ['version' => $version, 'runs' => $own]);

        return $own !== '' ? $own : 'default';
    }

    private function versionAsked(?string $slicer): string
    {
        return trim((string) ($slicer ?: ($this->config['slicer'] ?? '')));
    }

    /** A machine that changes whole tools (Prusa INDX): its machine profile is named after it (FarmPrinter::isToolChanger). */
    public static function isToolChangerProfile(?string $machineProfile): bool
    {
        return str_contains(strtolower((string) $machineProfile), 'indx');
    }
}
