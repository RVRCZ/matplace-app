<?php

namespace App\Domain\Tools;

use App\Domain\Farm\FarmRefusal;
use App\Domain\Farm\OrderService;
use App\Engines\Exceptions\EngineException;
use App\Engines\Repair\PythonTool;
use App\Jobs\ProcessModelFile;
use App\Models\AnonymousSession;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A whole village (or any larger area) composed of several tiles (/tools/map, type "place", area "village" or
 * "rect"; docs/W.md section 11). The area is cut into a grid of tiles at ONE scale on ONE common zero of heights:
 * every tile is a closed solid of its own, as large as the plate picked, and two neighbours are the same surface
 * along their common edge (map_measured.py builds each tile with a rim of the neighbours' measurements and cuts the
 * rim away). Underneath every tile its place is sunk ("B3": column B from the west, row 3 from the north).
 *
 * The page's file is the picture of the whole composition (light builds of the tiles side by side); every tile is a
 * model file of its own (downloaded and looked at one by one). The composition is ordered as ONE order (docs/W.md
 * section 12), the way a giant statue is (App\Domain\Farm\GiantPrints): the composition's file names its tiles as
 * parts (`tool_params.parts` = tile_01…, their solids in `parts/`), the customer sees one order, one price and one
 * delivery, and when it is paid every tile becomes a child order the farm slices and prints on its own.
 *
 * "The whole village" is its built-up part: the municipality's outline of the register takes in fields and woods
 * (Útušice: 4 × 8 km for a village of 800 m), so the tiles are those of the grid that hold buildings of the group of
 * houses the chosen point belongs to (the register's building points inside the municipality).
 */
final class MapVillage
{
    /** the most tiles one composition may have */
    public const MAX_TILES = 16;

    /** … and of the admin's own (Roman, 26 Dec 2026: the whole of Útušice at 1 : 500 is 72 tiles of 180 mm) */
    public const MAX_TILES_ADMIN = 90;

    /** the scales the page offers instead of the metres a tile shows: a tile then shows plate × scale */
    public const SCALES = [500, 1000, 1500, 2000];

    /** … and any other typed in; hundreds, so a tile of every plate is whole metres (250 mm × 100 = 25 m) and its grid keeps a small rim */
    public const OWN_SCALE = ['min' => 300, 'max' => 3000, 'step' => 100];

    /** the most columns or rows of a rectangle (9 × 9 = 81 stays under MAX_TILES_ADMIN; a visitor's rectangle ends at MAX_TILES) */
    public const MAX_SPAN = 9;

    /** a composition of more tiles than MAX_TILES has its picture made of coarser tiles: the page loads it whole */
    public const LIGHT_CELLS_MANY = 75;

    /** the windows a tile may show, metres (a tile of 1 km is the single map's business) */
    public const SIDES = [150, 250, 500];

    /** cells a side of the light build of a tile, for the picture of the composition */
    public const LIGHT_CELLS = 150;

    /** metres the common zero lies under the lowest ground of the grid */
    private const ZERO_UNDER = 0.25;

    /** mm between the tiles in the picture of the composition, so the cuts show */
    public const GAP = 1.0;

    /** a tile of the grid belongs to the village when it holds at least this many buildings */
    public const MIN_BUILDINGS = 5;

    /** groups of houses nearer than this (metres) are one village */
    private const JOIN_M = 100.0;

    private const EARTH = 6378137.0;

    public function __construct(private readonly MapProviders $providers, private readonly MapBuilder $maps, private readonly MapMonuments $monuments, private readonly PythonTool $python, private readonly OrderService $orders) {}

    /** The file of a built composition: what is ordered as one order with its tiles as parts (OrderService::inPieces). */
    public static function isCompositionFile(?ModelFile $f): bool
    {
        return $f !== null && $f->origin === 'tool' && $f->origin_ref === MapBuilder::KIND && ! empty($f->tool_params['notes']['tiles']) && ! empty($f->tool_params['parts']);
    }

    /** The name of a tile as a part of its composition's file: tile_01, tile_02… in the order of the tiles. */
    public static function partName(int $i): string
    {
        return sprintf('tile_%02d', $i + 1);
    }

    /** The mark of a part of a composition ("B3"), as it is sunk under the tile. */
    public static function labelOf(?ModelFile $f, string $part): string
    {
        $piece = collect((array) ($f?->tool_params['pieces'] ?? []))->firstWhere('name', $part);

        return (string) ($piece['label'] ?? $part);
    }

    /** Whether maps made of tiles are on offer (config maps.compositions, env MAP_COMPOSITIONS; off until such orders have their inquiry → offer flow). */
    public static function offered(): bool
    {
        return (bool) config('maps.compositions', false);
    }

    /**
     * Whether a person may preview and build a map made of tiles: while compositions are offered, everybody; while they are not, the
     * salespeople and the admins still do (their offers of a whole village, docs/W.md section 17). The public page, the price and the
     * order of a composition keep to offered() alone.
     */
    public static function offeredTo(?User $user): bool
    {
        return self::offered() || (bool) $user?->canSell();
    }

    /**
     * The texts for the switch's state: an item marked 'tiles' => true is said only while compositions are offered, one
     * marked 'tiles' => false only while they are not (its stand-in); the mark itself is taken off. An item that is only
     * a marked text (['tiles' => …, 'text' => '…'] in a list of plain paragraphs) comes back as the plain text. An item
     * with 'window' => [key => text] says those texts instead of its own while compositions are not offered (the list
     * keeps its length).
     *
     * @param  array<int, mixed>  $items
     * @return list<mixed>
     */
    public static function textsFor(array $items): array
    {
        $on = self::offered();
        $out = [];
        foreach ($items as $item) {
            if (is_array($item) && array_key_exists('tiles', $item)) {
                if ((bool) $item['tiles'] !== $on) {
                    continue;
                }
                unset($item['tiles']);
                $item = array_keys($item) === ['text'] ? $item['text'] : $item;
            }
            if (is_array($item) && array_key_exists('window', $item)) {
                $window = (array) $item['window'];
                unset($item['window']);
                $item = $on ? $item : array_merge($item, $window);
            }
            $out[] = $item;
        }

        return $out;
    }

    /** A text of the page that has a form of its own without tiles ("<key>.window"), used while compositions are not offered. */
    public static function text(string $key): string
    {
        return ! self::offered() && Lang::has($key.'.window') ? __($key.'.window') : __($key);
    }

    /** Whether a design is a composition of tiles. */
    public static function isComposition(array $params): bool
    {
        return ($params['type'] ?? '') === MapBuilder::PLACE && in_array($params['area'] ?? 'window', ['village', 'rect'], true);
    }

    /**
     * The grid of a tile: cells a side of the print and of the light build, and the rim (measured points and cells)
     * that is a whole number of both, so the grids of all tiles of a composition are one grid.
     *
     * @return array{cells: int, halo_px: int, halo_cells: int, light_cells: int, light_halo_cells: int}
     */
    public static function grid(int $n0, int $plateMm, int $lightCells = self::LIGHT_CELLS): array
    {
        $cells = $plateMm <= 200 ? (int) round($plateMm / 0.3) : 670;
        $gcd = function (int $a, int $b): int {
            while ($b !== 0) {
                [$a, $b] = [$b, $a % $b];
            }

            return $a;
        };
        $unit = intdiv($n0, $gcd($n0, $cells));
        $light = intdiv($n0, $gcd($n0, $lightCells));
        $step = intdiv($unit * $light, $gcd($unit, $light));
        $halo = (int) ceil(40 / $step) * $step;

        return ['cells' => $cells, 'halo_px' => $halo, 'halo_cells' => intdiv($halo * $cells, $n0), 'light_cells' => $lightCells, 'light_halo_cells' => intdiv($halo * $lightCells, $n0)];
    }

    /** The most tiles a person's composition may have. */
    public static function mostTiles(?User $user): int
    {
        return $user?->isAdmin() ? self::MAX_TILES_ADMIN : self::MAX_TILES;
    }

    /** The scale of the tiles from what was sent: hundreds, clamped into OWN_SCALE; null when none was picked ("side", no number). */
    public static function scale(mixed $v): ?int
    {
        if (! is_numeric($v) || ! is_finite((float) $v) || (float) $v <= 0) {
            return null;
        }
        ['min' => $min, 'max' => $max, 'step' => $step] = self::OWN_SCALE;

        return (int) max($min, min($max, round((float) $v / $step) * $step));
    }

    /** The metres a tile shows: what the picked scale makes of the plate, else the side picked (150, 250 or 500). */
    public static function tileMetres(array $clean): int
    {
        if ($scale = self::scale($clean['scale'] ?? null)) {
            return intdiv((int) $clean['plate'] * $scale, 1000);
        }

        return in_array((int) $clean['side'], self::SIDES, true) ? (int) $clean['side'] : 250;
    }

    /**
     * Which tiles the composition has: the grid over the area, every tile with its label and its corners.
     *
     * With `edge` = all every tile with a house belongs (else those with MIN_BUILDINGS at least). With `pick` (labels of the
     * grid) exactly those tiles are made; the grid and the labels stay as they are without it, so a tile keeps its name.
     *
     * @return array{area: string, name: string, k: float, tile_m: int, n0: int, plate: int, cols: int, rows: int, origin: array{0: float, 1: float}, tiles: list<array{label: string, row: int, col: int, box: array{0: float, 1: float, 2: float, 3: float}, buildings: int}>, scale: string, assembled: array{x: int, y: int}, buildings: int}
     *
     * @throws MapDataUnavailable `no_village` (no buildings round the point), `too_many_tiles`, `cuzk_down`
     */
    public function plan(array $clean, int $most = self::MAX_TILES): array
    {
        $lat = (float) $clean['lat'];
        $lon = (float) $clean['lon'];
        $tileM = self::tileMetres($clean);
        $least = ($clean['edge'] ?? '') === 'all' ? 1 : self::MIN_BUILDINGS;
        $plate = (int) $clean['size'];
        $k = 1 / cos(deg2rad($lat));
        $provider = $this->provider($lat, $lon);
        $res = $provider->resolution();
        $px = $res * $k;                                          // one measured point in Web Mercator
        $w = $tileM * $k;
        $cx = self::EARTH * deg2rad($lon);
        $cy = self::EARTH * log(tan(M_PI / 4 + deg2rad($lat) / 2));
        $name = '';
        $counts = [];
        if (($clean['area'] ?? '') === 'village') {
            $obec = $provider->municipality($lat, $lon);
            if (! $obec) {
                throw new MapDataUnavailable('no_village', 'no municipality at the point');
            }
            $name = (string) $obec['name'];
            $points = self::group($provider->buildingPoints($obec), $cx, $cy, self::JOIN_M * $k);
            if (count($points) < self::MIN_BUILDINGS) {
                throw new MapDataUnavailable('no_village', 'no buildings round the point');
            }
            $xs = array_column($points, 0);
            $ys = array_column($points, 1);
            // the grid is laid a few ways (shifted by quarters of a tile) and the one with the fewest tiles is taken,
            // of two with as many the one that holds more buildings; the tile of the chosen point always belongs
            $best = null;
            foreach ([0.0, 0.25, 0.5, 0.75] as $sx) {
                foreach ([0.0, 0.25, 0.5, 0.75] as $sy) {
                    $gx = min($xs) - 10 * $k - $sx * $w;
                    $gt = max($ys) + 10 * $k + $sy * $w;
                    $got = [];
                    foreach ($points as [$x, $y]) {
                        $key = (int) floor(($gt - $y) / $w).'|'.(int) floor(($x - $gx) / $w);
                        $got[$key] = ($got[$key] ?? 0) + 1;
                    }
                    $mine = (int) floor(($gt - $cy) / $w).'|'.(int) floor(($cx - $gx) / $w);
                    $kept = array_filter($got, fn (int $n, string $key) => $n >= $least || $key === $mine, ARRAY_FILTER_USE_BOTH);
                    // a grid that leaves more than a tenth of the houses out is taken only when no other does better
                    $score = [array_sum($kept) >= 0.9 * count($points) ? 0 : 1, count($kept), -array_sum($kept)];
                    if ($best === null || $score < $best[0]) {
                        $best = [$score, $gx, $gt, $kept, $mine];
                    }
                }
            }
            [, $ox, $top, $counts, $mine] = $best;
            $counts += [$mine => 0];
            $cols = max(array_map(fn (string $key) => (int) explode('|', $key)[1], array_keys($counts))) + 1;
            $rows = max(array_map(fn (string $key) => (int) explode('|', $key)[0], array_keys($counts))) + 1;
        } else {
            $cols = max(1, min(self::MAX_SPAN, (int) ($clean['cols'] ?? 2)));
            $rows = max(1, min(self::MAX_SPAN, (int) ($clean['rows'] ?? 2)));
            $ox = $cx - $cols * $w / 2;
            $top = $cy + $rows * $w / 2;
        }
        // the grid's corner on a whole measured point of the country's raster: the tiles' points are then the same points
        $ox = round($ox / $px) * $px;
        $top = round($top / $px) * $px;
        $tiles = [];
        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                $has = $counts[$r.'|'.$c] ?? 0;
                if ($counts && ! isset($counts[$r.'|'.$c])) {
                    continue;
                }
                $tiles[] = ['label' => self::label($r, $c), 'row' => $r, 'col' => $c, 'box' => [$ox + $c * $w, $top - ($r + 1) * $w, $ox + ($c + 1) * $w, $top - $r * $w], 'buildings' => $has];
            }
        }
        if (! $tiles) {
            throw new MapDataUnavailable('no_village', 'no tile holds buildings');
        }
        // the rows and columns that are left: a village's grid starts at its first tile
        $r0 = min(array_column($tiles, 'row'));
        $c0 = min(array_column($tiles, 'col'));
        foreach ($tiles as &$t) {
            $t['row'] -= $r0;
            $t['col'] -= $c0;
            $t['label'] = self::label($t['row'], $t['col']);
        }
        unset($t);
        $cols = max(array_column($tiles, 'col')) + 1;
        $rows = max(array_column($tiles, 'row')) + 1;
        $offered = array_column($tiles, 'label');
        if (! empty($clean['pick'])) {
            $own = array_column($tiles, null, 'label');
            $tiles = [];
            for ($r = 0; $r < $rows; $r++) {
                for ($c = 0; $c < $cols; $c++) {
                    if (in_array($label = self::label($r, $c), (array) $clean['pick'], true)) {
                        [$x, $y] = [$ox + ($c0 + $c) * $w, $top - ($r0 + $r) * $w];
                        $tiles[] = $own[$label] ?? ['label' => $label, 'row' => $r, 'col' => $c, 'box' => [$x, $y - $w, $x + $w, $y], 'buildings' => 0];
                    }
                }
            }
            if (! $tiles) {
                throw new MapDataUnavailable('no_village', 'none of the picked tiles is in the grid');
            }
        }
        if (count($tiles) > $most) {
            throw new MapDataUnavailable('too_many_tiles', count($tiles).' tiles');
        }
        // how large the tiles laid together are (the picked ones may leave a side of the grid empty)
        $span = fn (string $key): int => max(array_column($tiles, $key)) - min(array_column($tiles, $key)) + 1;

        return [
            'area' => (string) $clean['area'], 'name' => $name, 'k' => $k, 'tile_m' => $tileM, 'px_m' => $res, 'center' => [$lat, $lon], 'n0' => (int) round($tileM / $res), 'plate' => $plate, 'cols' => $cols, 'rows' => $rows,
            'origin' => [$ox + $c0 * $w, $top - $r0 * $w], 'tiles' => $tiles, 'scale' => MapBuilder::scaleOf($tileM, $plate), 'assembled' => ['x' => $span('col') * $plate, 'y' => $span('row') * $plate], 'offered' => $offered,
            'buildings' => array_sum(array_column($tiles, 'buildings')),
        ];
    }

    /** The provider of measurements that serves the composition's point (MapProviders). */
    private function provider(float $lat, float $lon): MapProvider
    {
        return $this->providers->for($lat, $lon) ?? throw new MapDataUnavailable('no_village', 'no provider covers the point');
    }

    /** "B3": column B from the west, row 3 from the north. */
    public static function label(int $row, int $col): string
    {
        return chr(65 + $col).($row + 1);
    }

    /**
     * The buildings of the group of houses nearest to the point: cells of `$join` with a building, those that touch
     * (also over one empty cell) are one group.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<array{0: float, 1: float}>
     */
    private static function group(array $points, float $cx, float $cy, float $join): array
    {
        $cells = [];
        $nearest = null;
        $least = INF;
        foreach ($points as $i => [$x, $y]) {
            $key = (int) floor($x / $join).'|'.(int) floor($y / $join);
            $cells[$key][] = $i;
            $d = ($x - $cx) ** 2 + ($y - $cy) ** 2;
            if ($d < $least) {
                $least = $d;
                $nearest = $key;
            }
        }
        if ($nearest === null) {
            return [];
        }
        $seen = [$nearest => true];
        $todo = [$nearest];
        $out = [];
        while ($todo) {
            $key = array_pop($todo);
            foreach ($cells[$key] as $i) {
                $out[] = $points[$i];
            }
            [$a, $b] = array_map('intval', explode('|', $key));
            for ($da = -2; $da <= 2; $da++) {
                for ($db = -2; $db <= 2; $db++) {
                    $next = ($a + $da).'|'.($b + $db);
                    if (isset($cells[$next]) && ! isset($seen[$next])) {
                        $seen[$next] = true;
                        $todo[] = $next;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * The picture of the area for the page: the aerial photograph of the whole grid with the tiles drawn and named.
     *
     * @return string the JPEG's path
     *
     * @throws MapDataUnavailable
     */
    public function picture(array $plan): string
    {
        $w = $plan['tile_m'] * $plan['k'];
        $box = [$plan['origin'][0], $plan['origin'][1] - $plan['rows'] * $w, $plan['origin'][0] + $plan['cols'] * $w, $plan['origin'][1]];
        $cell = (int) floor(900 / max($plan['cols'], $plan['rows']));
        $jpg = $this->provider((float) $plan['center'][0], (float) $plan['center'][1])->aerialOfBox($box, $cell * $plan['cols'], $cell * $plan['rows']);
        $img = imagecreatefromjpeg($jpg);
        $out = dirname($jpg).'/'.pathinfo($jpg, PATHINFO_FILENAME).'_'.substr(sha1((string) json_encode(array_column($plan['tiles'], 'label'))), 0, 10).'_grid.jpg';
        $white = imagecolorallocate($img, 255, 255, 255);
        $dark = imagecolorallocatealpha($img, 20, 30, 50, 55);
        $has = array_flip(array_column($plan['tiles'], 'label'));
        // a grid of many tiles: small names, so the houses under them stay in sight
        [$font, $char, $tall] = $cell < 100 ? [2, 6, 13] : [5, 12, 22];
        for ($r = 0; $r < $plan['rows']; $r++) {
            for ($c = 0; $c < $plan['cols']; $c++) {
                $label = self::label($r, $c);
                [$x, $y] = [$c * $cell, $r * $cell];
                if (! isset($has[$label])) {
                    imagefilledrectangle($img, $x, $y, $x + $cell - 1, $y + $cell - 1, $dark);     // not a tile of the composition
                    if (in_array($label, $plan['offered'] ?? [], true)) {
                        imagestring($img, $font, $x + 8, $y + 8, $label, $white);          // houses, but left out by hand: a click puts it back
                    }

                    continue;
                }
                imagesetthickness($img, $cell < 100 ? 2 : 3);
                imagerectangle($img, $x + 1, $y + 1, $x + $cell - 2, $y + $cell - 2, $white);
                $at = $cell < 100 ? 4 : 8;
                imagefilledrectangle($img, $x + $at, $y + $at, $x + $at + $char * strlen($label) + $at, $y + $at + $tall, $white);
                imagestring($img, $font, $x + $at + intdiv($at, 2) + 1, $y + $at + ($cell < 100 ? 0 : 3), $label, imagecolorallocate($img, 20, 30, 50));
            }
        }
        imagejpeg($img, $out, 86);
        imagedestroy($img);

        return $out;
    }

    /**
     * Builds the composition of a design: every tile (a model file of its own, ready), and at `$dst` the picture of
     * the whole for the page. Returns what BuildMap keeps of a map (bbox, triangles, notes).
     *
     * @param  callable(string): void  $stage
     * @return array{bbox: array{x: float, y: float, z: float}, volume_mm3: float, area_mm2: float, triangles: int, notes: array<string, mixed>}
     *
     * @throws MapDataUnavailable|EngineException|MapUnfinished
     */
    public function build(ModelFile $parent, string $dst, callable $stage, array $context = [], ?int $seconds = null): array
    {
        $t0 = microtime(true);
        $until = $seconds ? $t0 + $seconds : null;
        $clean = (array) $parent->tool_params;
        ['plan' => $plan, 'made' => $made, 'whole' => $whole, 'zero' => $zero, 'monuments' => $monuments] = $this->tiles($clean, $dst, $stage, $context, self::mostTiles($parent->owner_user_id ? User::find($parent->owner_user_id) : null), $until);
        $stage('tile_files');
        $tiles = [];
        $dir = dirname($dst).'/tiles';
        foreach ($made as $i => $one) {
            // a tile whose file an earlier job of this build made already is only read (MapUnfinished)
            $note = $dir.'/'.$one['tile']['label'].'.uuid';
            $file = is_file($note) ? ModelFile::where('uuid', (string) file_get_contents($note))->first() : null;
            if (! $file) {
                $file = $this->tileFile($parent, $clean, $plan, $one['tile'], $one['built'], $one['stl']);
                File::put($note, $file->uuid);
                if ($until && microtime(true) > $until && $i < count($made) - 1) {
                    throw new MapUnfinished(count($made), $i + 1);
                }
            }
            $n_ = $one['built']['notes'];
            $tiles[] = ['label' => $one['tile']['label'], 'row' => $one['tile']['row'], 'col' => $one['tile']['col'], 'uuid' => $file->uuid, 'ready' => $file->isReady(),
                'triangles' => (int) $one['built']['triangles'], 'bytes' => (int) $file->size_bytes, 'z' => (float) $one['built']['bbox']['z'], 'buildings' => (int) ($n_['tile']['buildings'] ?? $n_['buildings']), 'trees' => (int) ($n_['tile']['trees'] ?? $n_['trees']),
                'closed' => (bool) ($n_['mesh']['closed'] ?? false), 'seconds' => (float) $n_['seconds']];
        }
        // the tiles as the parts of the composition's own file: what the one order prints (the tile files keep their solids;
        // the parts are links to them where the disk allows, copies elsewhere)
        $partsDir = dirname($dst).'/parts';
        File::ensureDirectoryExists($partsDir);
        $parts = $pieces = $boxes = $grid = [];
        foreach ($made as $i => $one) {
            $part = self::partName($i);
            $src = Storage::disk(ModelFile::DISK)->path('files/'.$tiles[$i]['uuid'].'/original.stl');
            @unlink($partsDir.'/'.$part.'.stl');
            if (! @link($src, $partsDir.'/'.$part.'.stl')) {
                File::copy($src, $partsDir.'/'.$part.'.stl');
            }
            $b = $one['built']['bbox'];
            $x = $one['tile']['col'] * $plan['plate'];
            $y = ($plan['rows'] - 1 - $one['tile']['row']) * $plan['plate'];
            $parts[] = $part;
            $pieces[] = ['name' => $part, 'label' => $one['tile']['label'], 'volume_mm3' => (float) $one['built']['volume_mm3'], 'area_mm2' => (float) $one['built']['area_mm2'],
                'triangles' => (int) $one['built']['triangles'], 'bbox' => [$x, $y, 0.0, $x + (float) $b['x'], $y + (float) $b['y'], (float) $b['z']],
                // what the time of its print is estimated from besides its grams (PreSliceQuote::mapMinutes)
                'print' => (array) ($one['built']['notes']['print'] ?? [])];
            $boxes[$part] = [(float) $b['x'], (float) $b['y'], (float) $b['z']];
            // the grid of the tiles as the order page draws it (GiantMap::front reads x and z: columns from the west, rows from the north down)
            $grid[] = ['n' => $i + 1, 'part' => $part, 'label' => $one['tile']['label'], 'cell' => [$one['tile']['col'], 0, $plan['rows'] - 1 - $one['tile']['row']],
                'lo' => [$x, 0.0, $y], 'hi' => [$x + $plan['plate'], 1.0, $y + $plan['plate']]];
        }
        File::deleteDirectory($dir);
        $placed = [];
        foreach ($made as $one) {
            foreach ((array) $one['built']['notes']['monuments'] as $m) {
                if (empty($m['skipped']) && ! empty($m['id'])) {
                    $placed[$m['id']] = $m;
                }
            }
        }
        $first = $made[0]['built']['notes'];

        return [
            'bbox' => $whole['bbox'], 'volume_mm3' => 0.0, 'area_mm2' => 0.0, 'triangles' => (int) $whole['triangles'],
            // kept in the file's tool_params (BuildMap): the file is ordered by these parts
            'params' => ['parts' => $parts, 'pieces' => $pieces, 'parts_bbox' => $boxes, 'report' => ['map' => $grid]],
            'notes' => [
                'type' => 'place', 'method' => 'measured', 'area' => $plan['area'], 'village' => $plan['name'], 'scale' => $plan['scale'], 'groups' => $whole['groups'],
                'parts' => array_column($whole['groups'], 'part'), 'colors' => $first['colors'], 'exaggeration' => $first['exaggeration'],
                'tiles' => $tiles, 'cols' => $plan['cols'], 'rows' => $plan['rows'], 'tile_mm' => $plan['plate'], 'tile_m' => $plan['tile_m'],
                'assembled' => $plan['assembled'] + ['z' => max(array_column($tiles, 'z'))], 'zero_m' => $zero,
                'buildings' => array_sum(array_column($tiles, 'buildings')), 'trees' => array_sum(array_column($tiles, 'trees')), 'monuments' => array_values($placed),
                'monuments_made' => array_values((array) $monuments['report']), 'attribution' => $first['attribution'], 'regions' => [], 'color_changes' => [],
                'warnings' => array_values(array_filter([in_array(false, array_column($tiles, 'closed'), true) ? 'open_mesh' : null])),
                'tiles_triangles' => array_sum(array_column($tiles, 'triangles')), 'tiles_bytes' => array_sum(array_column($tiles, 'bytes')), 'seconds' => round(microtime(true) - $t0, 1),
            ],
        ];
    }

    /**
     * The tiles of a design built on disk (`dirname($dst)/tiles/<label>.stl` with their colour parts) and the picture of
     * the whole at `$dst`; no table is touched (the command line builds a village this way).
     *
     * @return array{plan: array<string, mixed>, made: list<array{tile: array<string, mixed>, built: array<string, mixed>, stl: string}>, whole: array<string, mixed>, zero: float, monuments: array<string, mixed>}
     *
     * @throws MapDataUnavailable|EngineException
     */
    public function tiles(array $clean, string $dst, callable $stage, array $context = [], int $most = self::MAX_TILES, ?float $until = null): array
    {
        // `$until`: past this moment the rest is left to the next job (MapUnfinished); what is done waits in `tiles/`
        $late = fn (int $done, int $all): bool => $until !== null && $done < $all && microtime(true) > $until;
        $dir = dirname($dst).'/tiles';
        File::ensureDirectoryExists($dir);
        $kept = fn (string $name): ?array => $until !== null && is_file($dir.'/'.$name.'.json') ? json_decode((string) file_get_contents($dir.'/'.$name.'.json'), true) : null;
        $keep = function (string $name, array $what) use ($dir, $until): void {
            if ($until !== null) {
                File::put($dir.'/'.$name.'.json', (string) json_encode($what, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
            }
        };
        if (! ($plan = $kept('plan'))) {
            $plan = $this->plan($clean, $most);
            $keep('plan', $plan);
        }
        $grid = self::grid($plan['n0'], $plan['plate'], count($plan['tiles']) > self::MAX_TILES ? self::LIGHT_CELLS_MANY : self::LIGHT_CELLS);
        $px = (float) $plan['px_m'] * $plan['k'];
        $provider = $this->provider((float) $plan['center'][0], (float) $plan['center'][1]);
        $h = $grid['halo_px'] * $px;
        $n = $plan['n0'] + 2 * $grid['halo_px'];
        $count = count($plan['tiles']);
        // the measurements of every tile with its rim (kept 30 days: a second build of the village fetches nothing)
        $sources = [];
        foreach ($plan['tiles'] as $i => $tile) {
            $stage('tile_data:'.($i + 1).'/'.$count);
            [$x0, $y0, $x1, $y1] = $tile['box'];
            $sources[$i] = $provider->sourcesOfBox([$x0 - $h, $y0 - $h, $x1 + $h, $y1 + $h], $n);
            if ($late($i + 1, $count)) {
                throw new MapUnfinished($count, $i + 1);
            }
        }
        $monuments = $kept('monuments') ?? ['models' => [], 'report' => []];
        if (! empty($clean['monuments']) && $kept('monuments') === null) {
            $w = $plan['tile_m'] * $plan['k'];
            $midX = $plan['origin'][0] + $plan['cols'] * $w / 2;
            $midY = $plan['origin'][1] - $plan['rows'] * $w / 2;
            $monuments = $this->monuments->forWindow(rad2deg(2 * atan(exp($midY / self::EARTH)) - M_PI / 2), rad2deg($midX / self::EARTH), (int) (max($plan['cols'], $plan['rows']) * $plan['tile_m']), fn (string $s) => $stage($s), $context, (float) $plan['plate'] / max(1.0, (float) $plan['tile_m']));
        }
        $keep('monuments', $monuments);
        $zero = $this->zero($plan, $provider, $sources[array_key_first($sources)]['height_range'] ?? null);
        $params = ['name' => '', 'size' => $plan['plate']] + $clean;
        $made = [];
        $light = [];
        foreach ($plan['tiles'] as $i => $tile) {
            $stage('tile:'.($i + 1).'/'.$count);
            if ($done = $kept($tile['label'])) {
                $light[] = $done['light'];
                $made[] = ['tile' => $tile] + $done['made'];

                continue;
            }
            [$x0, , , $y1] = $tile['box'];
            $mine = array_values(array_filter($monuments['models'], function (array $m) use ($tile, $h) {
                $x = self::EARTH * deg2rad((float) $m['lon']);
                $y = self::EARTH * log(tan(M_PI / 4 + deg2rad((float) $m['lat']) / 2));

                return $x > $tile['box'][0] - $h * 0.8 && $x < $tile['box'][2] + $h * 0.8 && $y > $tile['box'][1] - $h * 0.8 && $y < $tile['box'][3] + $h * 0.8;
            }));
            $base = MapBuilder::measuredOf($params, $sources[$i], $mine);
            $at = ['label' => $tile['label'], 'halo_px' => $grid['halo_px'], 'zero_m' => $zero, 'origin_px' => [(int) round(($x0 - $h) / $px), (int) round(-($y1 + $h) / $px)]];
            $stl = $dir.'/'.$tile['label'].'.stl';
            $built = $this->maps->buildMeasured($base + ['tile' => $at + ['cells' => $grid['cells'], 'halo_cells' => $grid['halo_cells']]], $stl, 300);
            $thin = $this->maps->buildMeasured($base + ['no_design' => true, 'tile' => $at + ['cells' => $grid['light_cells'], 'halo_cells' => $grid['light_halo_cells'], 'label' => '']], $dir.'/'.$tile['label'].'.light.stl', 300);
            foreach (['.light.stl.design.3mf', '.light.stl.top.png', '.light.stl.stage', '.stl.stage'] as $ext) {
                @unlink($dir.'/'.$tile['label'].$ext);
            }
            $light[] = ['stl' => str_replace('\\', '/', $dir.'/'.$tile['label'].'.light.stl'), 'groups' => $thin['notes']['groups'],
                'dx' => $tile['col'] * ($plan['plate'] + self::GAP), 'dy' => ($plan['rows'] - 1 - $tile['row']) * ($plan['plate'] + self::GAP)];
            $made[] = ['tile' => $tile, 'built' => $built, 'stl' => $stl];
            $keep($tile['label'], ['made' => ['built' => $built, 'stl' => $stl], 'light' => $light[$i]]);
            if ($late($i + 1, $count)) {
                throw new MapUnfinished($count, $i + 1);
            }
        }
        if (! is_file($dst) || ! ($whole = $kept('whole'))) {
            $stage('composing');
            $whole = $this->run('compose', ['tiles' => $light], $dst, 180);
            $keep('whole', $whole);
        }
        foreach ($light as $l) {
            @unlink($l['stl']);
        }

        return ['plan' => $plan, 'made' => $made, 'whole' => $whole, 'zero' => (float) $zero, 'monuments' => $monuments];
    }

    /**
     * The common zero of the grid (metres above the sea), read from the ground of the WHOLE grid with its rim: a village
     * printed a few picked tiles at a time stands on the same zero as one built at once, so its tiles meet in height.
     */
    private function zero(array $plan, MapProvider $provider, ?array $range): float
    {
        // the wider of the two rims a tile of this size may have: which one it has depends on how many tiles there are (grid),
        // and the zero must not
        $rim = max(array_map(fn (int $light) => self::grid($plan['n0'], $plan['plate'], $light)['halo_px'], [self::LIGHT_CELLS, self::LIGHT_CELLS_MANY])) * (float) $plan['px_m'] * $plan['k'];
        $side = max($plan['cols'], $plan['rows']) * $plan['tile_m'] * $plan['k'] + 2 * $rim;
        [$x, $y] = [$plan['origin'][0] - $rim, $plan['origin'][1] + $rim];
        $n = (int) min(2048, ceil($side / $plan['k']));              // a point a metre (the ground is measured every two)
        $dmr = $provider->groundOfBox([$x, $y - $side, $x + $side, $y], $n);

        // (a tile reads the ground twice as finely and stands on its own lowest point if that is lower: ZERO_UNDER keeps it above)
        return round($this->run('zero', ['height_range' => $range, 'windows' => [['dmr' => $dmr, 'raster_px' => $n]]], null, 120)['zero_m'] - self::ZERO_UNDER, 3);
    }

    /** One tile as a model file of its own, ready for the calculator and the farm. */
    private function tileFile(ModelFile $parent, array $clean, array $plan, array $tile, array $built, string $stl): ModelFile
    {
        $uuid = (string) Str::uuid();
        $rel = 'files/'.$uuid.'/original.stl';
        $path = Storage::disk(ModelFile::DISK)->path($rel);
        File::ensureDirectoryExists(dirname($path));
        File::move($stl, $path);
        foreach (['.design.3mf', '.top.png'] as $ext) {
            if (is_file($stl.$ext)) {
                File::move($stl.$ext, $path.$ext);
            }
        }
        @unlink($stl.'.stage');
        $notes = array_diff_key($built['notes'], ['regions' => 1, 'color_changes' => 1, 'colors' => 1]);
        $name = Str::slug($plan['name'] ?: ($clean['place'] ?? '') ?: 'map') ?: 'map';
        $file = ModelFile::create([
            'uuid' => $uuid, 'owner_user_id' => $parent->owner_user_id, 'anonymous_session_id' => $parent->anonymous_session_id,
            'original_name' => 'map-'.$name.'-'.$tile['label'].'-'.$plan['plate'].'.stl', 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => filesize($path), 'sha256' => hash_file('sha256', $path),
            'storage_path' => $rel, 'origin' => 'tool', 'origin_ref' => MapBuilder::KIND, 'status' => ModelFile::STATUS_UPLOADED,
            'tool_params' => ['area' => 'tile', 'tile' => $tile['label'], 'village' => $parent->uuid, 'name' => '', 'notes' => $notes, 'regions' => [], 'color_changes' => [], 'multi_material' => false] + $clean,
        ]);
        ProcessModelFile::dispatchSync($file->id);

        return $file->refresh();
    }

    /**
     * The tiles of a composition as model files, in the order of their labels.
     *
     * @return list<array{label: string, file: ModelFile}>
     */
    public static function tilesOf(ModelFile $parent): array
    {
        $rows = (array) ($parent->tool_params['notes']['tiles'] ?? []);
        $files = ModelFile::whereIn('uuid', array_column($rows, 'uuid'))->get()->keyBy('uuid');
        $out = [];
        foreach ($rows as $row) {
            $f = $files[$row['uuid']] ?? null;
            if ($f && ($f->tool_params['village'] ?? null) === $parent->uuid) {
                $out[] = ['label' => (string) $row['label'], 'file' => $f];
            }
        }

        return $out;
    }

    /**
     * What the composition costs: ONE price for the one order it is (the farm's price before the slice over the sum of
     * its tiles, each estimated as the map it is: PreSliceQuote::tileRows), with the tiles' own minutes and grams.
     *
     * @return array{count: int, total: float, currency: string, minutes: int, grams: float, days: int, boxes: int, tiles: list<array{label: string, minutes: int, grams: float}>}|null null when the farm cannot name a price
     */
    public function quote(ModelFile $parent, ?User $user, ?AnonymousSession $session, ?string $material = null): ?array
    {
        if (! self::isCompositionFile($parent)) {
            return null;
        }
        $q = $this->orders->quoteForFile($parent, $user, $session, 1, $material);
        if (! $q) {
            return null;
        }
        $rows = array_map(fn (array $r) => ['label' => self::labelOf($parent, (string) $r['part']), 'minutes' => (int) $r['minutes'], 'grams' => (float) $r['grams']], (array) ($q['parts'] ?? []));

        return ['count' => count($rows), 'total' => (float) $q['total'], 'currency' => (string) $q['currency'], 'minutes' => (int) $q['minutes'], 'grams' => (float) $q['grams'],
            'days' => (int) ($q['giant']['days'] ?? 0), 'boxes' => (int) ($q['giant']['boxes'] ?? 1), 'tiles' => $rows];
    }

    /**
     * The composition as ONE order: the customer sees one order, one price and one delivery; when it is paid, its tiles
     * become child orders the farm slices and prints one by one (GiantPrints, as the parts of a giant statue). The
     * note names the composition and its grid.
     *
     * @throws FarmRefusal
     */
    public function order(ModelFile $parent, ?User $user, ?AnonymousSession $session, ?string $material = null): FarmOrder
    {
        $notes = (array) ($parent->tool_params['notes'] ?? []);
        $note = MapBuilder::many('map.order.note', count((array) ($notes['tiles'] ?? [])), ['name' => ($notes['village'] ?? '') ?: (string) ($parent->tool_params['place'] ?? ''),
            'grid' => ($notes['cols'] ?? 1).' × '.($notes['rows'] ?? 1), 'mm' => (int) ($notes['tile_mm'] ?? 180)]);

        return $this->orders->create($user, $parent, 'standard', MapBuilder::PRINT['strength'], 'mm', 1, 1.0, null, MapBuilder::PRINT['supports'], null, null, null, null, null, $material, null, $session, ['note' => $note]);
    }

    /** @return array<string, mixed> */
    private function run(string $command, array $spec, ?string $dst, int $timeout): array
    {
        $json = storage_path('app/tmp/map/'.Str::uuid().'.json');
        File::ensureDirectoryExists(dirname($json));
        File::put($json, (string) json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        try {
            $r = $this->python->runScript('map_measured.py', array_values(array_filter([$command, $json, $dst])), $timeout);
        } finally {
            @unlink($json);
        }
        if (empty($r['ok'])) {
            throw new EngineException((string) ($r['code'] ?? $r['error'] ?? 'map_failed'));
        }

        return $r;
    }
}
