<?php

namespace App\Console\Commands;

use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapMonuments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * A place from measurements built from the command line, through the very path the page uses (MapCuzk fetches,
 * engines/python/map_measured.py builds): for trying a place, for the numbers in docs/W.md section 10, and for putting
 * a ready monument model into the library. Touches no table of the site.
 *
 *   php artisan matplace:map-place 49.678195 13.390385 250 --plate=180 --ground=1.5 --out=C:/tmp/map_tool/utusice
 *   php artisan matplace:map-place --keep=Q1124051 --stl=C:/tmp/dmr/lm/katedrala.normalized.stl --name="katedrála sv. Bartoloměje"
 *
 * With --monuments new models may be generated (40 Tripo credits each, capped by config/maps.php).
 */
class MapPlace extends Command
{
    protected $signature = 'matplace:map-place {lat? : latitude of the centre} {lon? : longitude} {side=250 : the window in metres}
        {--plate=180 : the plate in mm} {--ground=1.5 : the ground enlarged this many times} {--cell= : the grid cell in mm (default: by the plate)}
        {--name= : the name on the strip in front} {--no-trees : without trees} {--monuments : lay the monuments (library, and new ones within the caps)}
        {--library : lay only monuments already in the library (nothing is generated)} {--out= : folder for the files (default storage/app/tmp/map-place)}
        {--keep= : a Wikidata id: put --stl into the monuments library under it and stop} {--stl= : the model for --keep} {--kind=building : building | point (for --keep, a note only)}';

    protected $description = 'Build a faithful model of a place in Czechia from the survey\'s measurements (the map tool\'s "place" type)';

    public function handle(MapBuilder $maps): int
    {
        if ($qid = (string) $this->option('keep')) {
            $stl = (string) $this->option('stl');
            if (! preg_match('/^Q\d+$/', $qid) || ! is_file($stl)) {
                $this->error('--keep needs a Wikidata id (Q…) and --stl an existing file');

                return self::FAILURE;
            }
            $this->line('kept: '.MapMonuments::keep($qid, $stl, ['name' => (string) $this->option('name'), 'kind' => (string) $this->option('kind'), 'source' => 'put in by hand']));

            return self::SUCCESS;
        }
        if ($this->argument('lat') === null || $this->argument('lon') === null) {
            $this->error('lat and lon are needed');

            return self::FAILURE;
        }
        $clean = MapBuilder::clean([
            'lat' => (float) $this->argument('lat'), 'lon' => (float) $this->argument('lon'), 'type' => MapBuilder::PLACE, 'side' => (string) (int) $this->argument('side'),
            'plate' => (string) (int) $this->option('plate'), 'ground' => (string) $this->option('ground'), 'trees' => ! $this->option('no-trees'),
            'monuments' => (bool) ($this->option('monuments') || $this->option('library')), 'name' => (string) $this->option('name'),
        ]);
        // sizes the page does not offer are still built here (a trial is a trial)
        $clean['side'] = (string) (int) $this->argument('side');
        $clean['size'] = (int) $this->option('plate');
        $clean['exaggeration'] = (float) $this->option('ground');
        if ($this->option('cell')) {
            $clean['cell'] = (float) $this->option('cell');
        }
        if ($this->option('library')) {
            config(['maps.monuments.per_map' => 0]);
        }
        $out = rtrim((string) ($this->option('out') ?: storage_path('app/tmp/map-place')), '/\\');
        File::ensureDirectoryExists($out);
        $t = microtime(true);
        $sources = $maps->measuredSources($clean, fn (string $s) => $this->line('  fetching: '.$s));
        $fetch = microtime(true) - $t;
        $t = microtime(true);
        $built = $maps->buildMeasured($sources, $out.'/model.stl');
        $build = microtime(true) - $t;
        File::put($out.'/report.json', (string) json_encode(['fetch_s' => round($fetch, 1), 'build_s' => round($build, 1), 'stl_bytes' => filesize($out.'/model.stl'), 'sources' => array_diff_key($sources, ['params' => 1]),
            'monuments' => $sources['monument_report'] ?? []] + $built, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $n = $built['notes'];
        $this->line(sprintf('fetch %.1f s, build %.1f s | %d triangles, STL %.1f MB, design 3MF %.1f MB (%d triangles) | %s × %s × %s mm | scale %s',
            $fetch, $build, $built['triangles'], filesize($out.'/model.stl') / 1e6, $n['design']['bytes'] / 1e6, $n['design']['triangles'], $built['bbox']['x'], $built['bbox']['y'], $built['bbox']['z'], $n['scale']));
        $this->line('roofs '.json_encode($n['roofs']).' trees '.$n['trees'].' closed '.json_encode($n['mesh']).' monuments '.json_encode($n['monuments'], JSON_UNESCAPED_UNICODE));
        $this->line('files in '.$out);

        return self::SUCCESS;
    }
}
