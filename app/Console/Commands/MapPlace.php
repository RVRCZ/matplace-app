<?php

namespace App\Console\Commands;

use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapMonuments;
use App\Domain\Tools\MapVillage;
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
        {--keep= : a Wikidata id: put --stl into the monuments library under it and stop} {--stl= : the model for --keep} {--kind=building : building | point (for --keep, a note only)} {--top= : the true height of the top in metres (for --keep: a spire the survey measures too low)}
        {--credits : fill in the credits of the photographs in the monuments library (Wikimedia Commons) and stop}
        {--plain : without the detail of the topographic map (lines as before it)} {--land= : the kinds of land as steps of this many mm (0.2, 0.4)} {--levels= : their levels, e.g. field:0,meadow:1,orchard:1,garden:1} {--fence= : mm of the fence round a garden (0 = none)} {--furrow= : mm of the furrows of a field (0 = none)} {--tools= : parts share the filaments of a printer with this many tools}
        {--village : the built-up part of the village round the point, cut into tiles (side = metres a tile)} {--rect= : columns x rows of tiles round the point, e.g. 2x2}
        {--scale= : tiles of 1 : this (300 to 3000; the side follows from the plate)} {--all : every tile with a house, not only those with five} {--pick= : only these tiles, e.g. B2,B3}';

    protected $description = 'Build a faithful model of a place in Czechia from the survey\'s measurements (the map tool\'s "place" type)';

    public function handle(MapBuilder $maps): int
    {
        if ($this->option('credits')) {
            foreach (app(MapMonuments::class)->backfillCredits() as $row) {
                $this->line($row['id'].' '.$row['photo'].': '.($row['credit'] ? json_encode($row['credit'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : 'no answer'));
            }

            return self::SUCCESS;
        }
        if ($qid = (string) $this->option('keep')) {
            $stl = (string) $this->option('stl');
            if (! preg_match('/^Q\d+$/', $qid) || ! is_file($stl)) {
                $this->error('--keep needs a Wikidata id (Q…) and --stl an existing file');

                return self::FAILURE;
            }
            $this->line('kept: '.MapMonuments::keep($qid, $stl, ['name' => (string) $this->option('name'), 'kind' => (string) $this->option('kind'), 'source' => 'put in by hand'] + (is_numeric($this->option('top')) ? ['top_m' => (float) $this->option('top')] : [])));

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
        config(['maps.measured.detail' => ! $this->option('plain') && config('maps.measured.detail', true)]);
        if (is_numeric($this->option('land'))) {
            config(['maps.measured.land_step' => (float) $this->option('land')]);
        }
        if (preg_match_all('/([a-z]+):(\d)/', (string) $this->option('levels'), $lv)) {
            config(['maps.measured.land_levels' => array_combine($lv[1], array_map('intval', $lv[2]))]);
        }
        if (is_numeric($this->option('fence'))) {
            config(['maps.measured.land_fence' => (float) $this->option('fence')]);
        }
        if (is_numeric($this->option('furrow'))) {
            config(['maps.measured.land_furrow' => (float) $this->option('furrow')]);
        }
        if (is_numeric($this->option('tools'))) {
            config(['maps.measured.tools' => (int) $this->option('tools')]);
        }
        $out = rtrim((string) ($this->option('out') ?: storage_path('app/tmp/map-place')), '/\\');
        File::ensureDirectoryExists($out);
        if ($this->option('village') || $this->option('rect')) {
            return $this->composition($clean, $out);
        }
        $t = microtime(true);
        $sources = $maps->measuredSources($clean, fn (string $s) => $this->line('  fetching: '.$s));
        $fetch = microtime(true) - $t;
        // what the builder is given, kept beside the model: the same build can be run again by hand (map_measured.py build)
        File::put($out.'/params.json', (string) json_encode(array_diff_key($sources, ['monument_report' => 1]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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

    /** A composition of tiles on disk: <out>/tiles/<label>.stl, <out>/model.stl (the picture of the whole), <out>/report.json. */
    private function composition(array $clean, string $out): int
    {
        $clean['area'] = $this->option('village') ? 'village' : 'rect';
        if (preg_match('/^([1-9])x([1-9])$/', (string) $this->option('rect'), $m)) {
            [$clean['cols'], $clean['rows']] = [$m[1], $m[2]];
        }
        $clean['plate'] = $clean['size'];
        $clean['scale'] = (string) $this->option('scale');
        $clean['edge'] = $this->option('all') ? 'all' : 'dense';
        $clean['pick'] = array_filter(explode(',', (string) $this->option('pick')));
        $t = microtime(true);
        $r = app(MapVillage::class)->tiles($clean, $out.'/model.stl', fn (string $s) => $this->line('  '.$s), [], MapVillage::MAX_TILES_ADMIN);
        $rows = [];
        foreach ($r['made'] as $one) {
            $n = $one['built']['notes'];
            $rows[] = ['label' => $one['tile']['label'], 'row' => $one['tile']['row'], 'col' => $one['tile']['col'], 'triangles' => $one['built']['triangles'], 'bytes' => filesize($one['stl']), 'bbox' => $one['built']['bbox'],
                'seconds' => $n['seconds'], 'mesh' => $n['mesh'], 'buildings' => $n['tile']['buildings'] ?? $n['buildings'], 'trees' => $n['tile']['trees'] ?? $n['trees'], 'groups' => $n['groups'], 'print' => $n['print'] ?? []];
            $this->line(sprintf('  %s: %d triangles, %.1f MB, %s x %s x %s mm, %.1f s, %s', $one['tile']['label'], $one['built']['triangles'], filesize($one['stl']) / 1e6, $one['built']['bbox']['x'], $one['built']['bbox']['y'], $one['built']['bbox']['z'], $n['seconds'], json_encode($n['mesh'])));
        }
        $plan = $r['plan'];
        File::put($out.'/report.json', (string) json_encode(['seconds' => round(microtime(true) - $t, 1), 'plan' => array_diff_key($plan, ['tiles' => 1]), 'zero_m' => $r['zero'], 'tiles' => $rows, 'whole' => $r['whole'], 'monuments' => $r['monuments']['report']], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->line(sprintf('%s: %d tiles (%d x %d), %d triangles, %.1f MB in all, assembled %d x %d mm, scale %s, zero %.2f m, %.1f s | the picture: %d triangles',
            $plan['name'] ?: 'rectangle', count($rows), $plan['cols'], $plan['rows'], array_sum(array_column($rows, 'triangles')), array_sum(array_column($rows, 'bytes')) / 1e6, $plan['assembled']['x'], $plan['assembled']['y'], $plan['scale'], $r['zero'], microtime(true) - $t, $r['whole']['triangles']));
        $this->line('files in '.$out);

        return self::SUCCESS;
    }
}
