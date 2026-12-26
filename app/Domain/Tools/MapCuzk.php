<?php

namespace App\Domain\Tools;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The measurements of the Czech state survey (ČÚZK) a faithful model of a place is made of (/tools/map, type "place",
 * docs/W.md section 10), fetched by PHP and put on disk for engines/python/map_measured.py, which never touches the
 * network. All of it is open data under CC BY 4.0, without a key; the credit is "© ČÚZK".
 *
 *   heights   ags.cuzk.cz/arcgis2 …/dmp/ImageServer (the surface with roofs and trees, 0.5 m a pixel) and
 *             …/dmr5g/ImageServer (the bare ground), float TIFF, asked for in tiles of at most TILE pixels
 *   photo     ags.cuzk.cz/arcgis1 …/ORTOFOTO/MapServer/export (JPEG)
 *   vectors   ags.cuzk.cz/arcgis …/RUIAN/MapServer/3 (building footprints of the cadastre), ZABAGED_POLOHOPIS 99
 *             (buildings incl. barns), 105 (sheds), 79/80/84/83 (roads, streets, tracks), 93 (streams), 132 (water);
 *             with the detail of the topographic map (config maps.measured.detail, docs/W.md section 15) also 82
 *             (footpaths), 75/76 (railways, sidings) and the attributes that tell a kept track from a field track, a
 *             stream in a pipe from an open one, an orchard from a garden
 *   address   …/RUIAN/MapServer/1 (address points: `adresa`, `cislodomovni`, `psc`)
 *
 * One request at a time from the whole application (a slot, like Overpass), a User-Agent that names us, answers kept
 * 30 days under storage/app/maps/cuzk/<sha1 of the window>. Tests never come here: Http::fake().
 */
final class MapCuzk implements MapProvider
{
    public const IMAGE = 'https://ags.cuzk.cz/arcgis2/rest/services/%s/ImageServer/exportImage';

    public const PHOTO = 'https://ags.cuzk.cz/arcgis1/rest/services/ORTOFOTO/MapServer/export';

    public const VECTOR = 'https://ags.cuzk.cz/arcgis/rest/services/%s/MapServer/%d/query';

    public const ATTRIBUTION = '© ČÚZK';

    /** the credit as the files carry it */
    public const CREDIT = '© ČÚZK (DMP 1G, DMR 5G, Ortofoto, RÚIAN, ZABAGED®), CC BY 4.0';

    /** metres a pixel of the measured heights */
    public const PX = 0.5;

    /** metres above the sea a point in Czechia can lie at (115 m at Hřensko, 1 603 m on Sněžka, roofs and masts on top): anything else is no measurement */
    public const HEIGHTS = [90.0, 1900.0];

    /** the largest picture asked for in one request, pixels a side (the services allow 4096) */
    public const TILE = 2048;

    /** the vector layers of a window: name → [service, layer] */
    public const LAYERS = [
        'ruian' => ['RUIAN', 3], 'buildings' => ['ZABAGED_POLOHOPIS', 99], 'sheds' => ['ZABAGED_POLOHOPIS', 105],
        'road_79' => ['ZABAGED_POLOHOPIS', 79], 'road_80' => ['ZABAGED_POLOHOPIS', 80], 'road_84' => ['ZABAGED_POLOHOPIS', 84], 'road_83' => ['ZABAGED_POLOHOPIS', 83],
        'streams' => ['ZABAGED_POLOHOPIS', 93], 'water' => ['ZABAGED_POLOHOPIS', 132],
        // how the land is used (docs/W.md section 12): what the ground's colour starts from, the photograph corrects it
        'land_138' => ['ZABAGED_POLOHOPIS', 138], 'land_139' => ['ZABAGED_POLOHOPIS', 139], 'land_134' => ['ZABAGED_POLOHOPIS', 134], 'land_135' => ['ZABAGED_POLOHOPIS', 135],
        'land_142' => ['ZABAGED_POLOHOPIS', 142], 'land_123' => ['ZABAGED_POLOHOPIS', 123], 'land_115' => ['ZABAGED_POLOHOPIS', 115],
    ];

    /** the layers only the detail asks for (footpaths, railways, sidings); one that does not answer is left out, never a reason to fail a map */
    public const DETAIL = ['path_82' => ['ZABAGED_POLOHOPIS', 82], 'rail_75' => ['ZABAGED_POLOHOPIS', 75], 'rail_76' => ['ZABAGED_POLOHOPIS', 76],
        // the cadastre's lots with their kind (5 = a garden): where the gardens are and where their fences run
        'lots' => ['RUIAN', 5],
        // pipelines above the ground (89, with their medium) and bridges (73)
        'pipes' => ['ZABAGED_POLOHOPIS', 89], 'bridges' => ['ZABAGED_POLOHOPIS', 73]];

    /**
     * The attributes the detail keeps with a layer's features: the kind of a track (026 kept, 025 not kept), of a stream
     * (004 under the ground), of an orchard or garden (ZA garden), the number of a railway's tracks. Such a layer is kept
     * in a file of its own name (`<layer>.a.json`), so an answer stored without attributes is never taken for one with them.
     */
    public const FIELDS = ['road_83' => 'typcesty_k', 'streams' => 'typtoku_k', 'land_135' => 'typ_pudy_k', 'lots' => 'druhpozemkukod', 'rail_75' => 'pocetkolej', 'rail_76' => 'pocetkolej'];

    /**
     * The land-use layers by what they say of the ground: arable land (138), grass, kept greenery, gardens and woods
     * (139, 134, 135, 142), car parks (123), other ground inside settlements (115: yards, squares; paved more often than not).
     * A layer that does not answer is left out: the photograph alone then decides (never a reason to fail a map).
     */
    public const LAND = ['field' => ['land_138'], 'grass' => ['land_139', 'land_134', 'land_135', 'land_142'], 'paved' => ['land_123'], 'built' => ['land_115']];

    public function key(): string
    {
        return 'cuzk';
    }

    public function resolution(): float
    {
        return self::PX;
    }

    public function attribution(): string
    {
        return self::CREDIT;
    }

    private const EARTH = 6378137.0;

    /** Roughly Czechia (its bounding box): only there the survey is asked at all; the heights themselves say the rest. */
    public static function covers(float $lat, float $lon): bool
    {
        return $lat >= 48.55 && $lat <= 51.06 && $lon >= 12.09 && $lon <= 18.87;
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} the window in Web Mercator: xmin, ymin, xmax, ymax (a square `sideM` true metres across) */
    public static function window(float $lat, float $lon, float $sideM): array
    {
        $cx = self::EARTH * deg2rad($lon);
        $cy = self::EARTH * log(tan(M_PI / 4 + deg2rad($lat) / 2));
        $half = $sideM / 2 / cos(deg2rad($lat));

        return [$cx - $half, $cy - $half, $cx + $half, $cy + $half];
    }

    /** The point of a window a click fell on: fractions from its left and top edge → [lat, lon]. */
    public static function pointAt(float $lat, float $lon, float $sideM, float $fx, float $fy): array
    {
        [$x0, $y0, $x1, $y1] = self::window($lat, $lon, $sideM);
        $x = $x0 + ($x1 - $x0) * $fx;
        $y = $y1 - ($y1 - $y0) * $fy;

        return [round(rad2deg(2 * atan(exp($y / self::EARTH)) - M_PI / 2), 6), round(rad2deg($x / self::EARTH), 6)];
    }

    /**
     * Everything the builder needs of a window, fetched or taken from the cache: the shape of params.json without
     * the page's settings (map_measured.py). `$stage` is told what is being fetched.
     *
     * @return array<string, mixed>
     *
     * @throws MapDataUnavailable `cuzk_down` with which request failed
     */
    public function sources(float $lat, float $lon, int $sideM, ?callable $stage = null): array
    {
        return ['center' => [$lat, $lon], 'side_m' => $sideM] + $this->sourcesOf($this->dir($lat, $lon, $sideM), self::window($lat, $lon, $sideM), (int) round($sideM / self::PX), $stage);
    }

    /**
     * The same for a window given by its corners in Web Mercator (a tile of a composition with its rim, MapVillage):
     * `$n` measured points a side. The answer carries `box`, so the builder places the outlines exactly.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @return array<string, mixed>
     *
     * @throws MapDataUnavailable
     */
    public function sourcesOfBox(array $box, int $n, ?callable $stage = null): array
    {
        $lat = rad2deg(2 * atan(exp(($box[1] + $box[3]) / 2 / self::EARTH)) - M_PI / 2);
        $lon = rad2deg(($box[0] + $box[2]) / 2 / self::EARTH);
        $dir = MapData::root().'/cuzk/'.sha1(sprintf('box|%.2f|%.2f|%.2f|%.2f|%d', $box[0], $box[1], $box[2], $box[3], $n));

        return ['center' => [round($lat, 7), round($lon, 7)], 'side_m' => $n * self::PX, 'box' => array_map(fn ($v) => round($v, 4), $box)] + $this->sourcesOf($dir, $box, $n, $stage);
    }

    public function groundOfBox(array $box, int $n): array
    {
        $dir = MapData::root().'/cuzk/'.sha1(sprintf('ground|%.2f|%.2f|%.2f|%.2f|%d', $box[0], $box[1], $box[2], $box[3], $n));

        return $this->tiles($dir, 'dmr', $box, $n, fn (array $b, int $w, int $h) => $this->heights('dmr5g', $b, $w, $h), 'tif');
    }

    /** @return array<string, mixed> the files of one window: heights, photograph, outlines */
    private function sourcesOf(string $dir, array $box, int $n, ?callable $stage): array
    {
        $stage && $stage('heights');
        $dmp = $this->tiles($dir, 'dmp', $box, $n, fn (array $b, int $w, int $h) => $this->heights('dmp', $b, $w, $h), 'tif');
        $dmr = $this->tiles($dir, 'dmr', $box, $n, fn (array $b, int $w, int $h) => $this->heights('dmr5g', $b, $w, $h), 'tif');
        $stage && $stage('photo');
        $photoPx = min(2 * $n, 4000);
        $photo = $this->tiles($dir, 'orto', $box, $photoPx, fn (array $b, int $w, int $h) => $this->photo($b, $w, $h), 'jpg');
        $stage && $stage('outlines');
        $layers = [];
        $detail = (bool) config('maps.measured.detail', true);
        foreach (self::LAYERS + ($detail ? self::DETAIL : []) as $name => [$service, $layer]) {
            $fields = $detail ? (self::FIELDS[$name] ?? '') : '';
            if (str_starts_with($name, 'land_') || isset(self::DETAIL[$name])) {
                try {
                    $layers[$name] = $this->layer($dir, $name, $service, $layer, $box, $fields);
                } catch (MapDataUnavailable) {
                    $layers[$name] = null;                       // the ground's colour then comes from the photograph alone
                }

                continue;
            }
            $layers[$name] = $this->layer($dir, $name, $service, $layer, $box, $fields);
        }
        $land = array_map(fn (array $names) => array_values(array_filter(array_map(fn (string $n) => $layers[$n], $names))), self::LAND);

        return [
            'raster_px' => $n, 'px_m' => self::PX, 'provider' => $this->key(), 'attribution' => $this->attribution(), 'height_range' => self::HEIGHTS, 'dmp' => $dmp, 'dmr' => $dmr, 'orto' => ['px' => $photoPx, 'tiles' => $photo],
            'layers' => [
                'ruian' => $layers['ruian'], 'buildings' => $layers['buildings'], 'sheds' => $layers['sheds'],
                'roads' => ['79' => $layers['road_79'], '80' => $layers['road_80'], '84' => $layers['road_84'], '83' => $layers['road_83']],
                'streams' => $layers['streams'], 'water' => $layers['water'], 'land' => $land,
            ] + ($detail ? [
                'paths' => $layers['path_82'], 'rail' => ['75' => $layers['rail_75'], '76' => $layers['rail_76']],
                'lots' => $layers['lots'], 'pipes' => $layers['pipes'], 'bridges' => $layers['bridges'],
                // the kinds of land the builder can tell apart by height (params.detail.land): each a list of files
                'landuse' => array_map(fn (array $names) => array_values(array_filter(array_map(fn (string $n) => $layers[$n], $names))), ['field' => ['land_138'], 'meadow' => ['land_139'], 'orchard' => ['land_135'], 'garden' => ['land_135']]),
            ] : []),
        ];
    }

    /**
     * The aerial photograph of a window as one small JPEG (the page's picture of the area, clicked to move the centre).
     *
     * @throws MapDataUnavailable
     */
    public function aerial(float $lat, float $lon, int $sideM, int $px = 600): string
    {
        $path = $this->dir($lat, $lon, $sideM).'/aerial_'.$px.'.jpg';
        if (! $this->fresh($path)) {
            self::put($path, $this->photo(self::window($lat, $lon, $sideM), $px, $px));
        }

        return $path;
    }

    /**
     * Czech addresses a line may mean ("Akátová 435 Štěnovice", "Útušice 42"): the address points of the register
     * whose house number and words fit, at most six, as places of the map's search. Nothing when the line has no number.
     *
     * @return list<array{name: string, kind: string, country: string, display: string, lat: float, lon: float}>
     */
    public function addresses(string $q): array
    {
        $q = trim(preg_replace('/\s+/u', ' ', $q) ?? '');
        // a house number, not a piece of coordinates ("49.6777, 13.3911", "49,6777"); a comma after it is how an address is
        // written ("Akátová 435, Štěnovice"), so only a comma that goes on with a digit counts as a number's
        if (! preg_match('/(?<![\d.,])(\d{1,4})(?:\/\d+[a-z]?)?(?![\d.]|,\s*\d)/u', $q, $m)) {
            return [];
        }
        $words = array_values(array_filter(preg_split('/[\s,]+/u', mb_strtolower(preg_replace('/\b(?:č\.?\s?p\.?|č\.?\s?ev\.?|ev\.?\s?č\.?|E)?\d[\d\/a-z]*\b/iu', ' ', $q) ?? '')) ?: [], fn ($w) => mb_strlen($w) >= 3 && ! preg_match('/^\d/', $w)));
        if (! $words) {
            return [];
        }
        $where = 'cislodomovni = '.(int) $m[1];
        foreach (array_slice($words, 0, 3) as $w) {
            $where .= " AND UPPER(adresa) LIKE '%".str_replace(["'", '%', '_'], '', mb_strtoupper($w))."%'";
        }
        try {
            $this->slot();
            $res = Http::timeout(30)->withHeaders(['User-Agent' => MapData::USER_AGENT])->get(sprintf(self::VECTOR, 'RUIAN', 1), [
                'where' => $where, 'outFields' => 'adresa,cislodomovni,psc', 'returnGeometry' => 'true', 'outSR' => 4326, 'resultRecordCount' => 6, 'f' => 'geojson',
            ]);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ((array) ($res->ok() ? $res->json('features') : []) as $f) {
            $c = $f['geometry']['coordinates'] ?? null;
            $address = trim((string) ($f['properties']['adresa'] ?? ''));
            if (! is_array($c) || count($c) < 2 || $address === '') {
                continue;
            }
            $out[] = ['name' => $address, 'kind' => 'address', 'country' => 'Česko', 'display' => $address, 'lat' => round((float) $c[1], 6), 'lon' => round((float) $c[0], 6)];
        }

        return $out;
    }

    /**
     * The municipality a point lies in (the register's layer of municipalities): its code, name and outline in Web
     * Mercator, simplified to 5 m. Null when the point is in none (outside Czechia) or the register does not answer.
     *
     * @return array{code: int, name: string, rings: list<list<array{0: float, 1: float}>>}|null
     */
    public function municipality(float $lat, float $lon): ?array
    {
        $path = MapData::root().'/cuzk/obec/'.sha1(sprintf('%.4f|%.4f', $lat, $lon)).'.json';
        if (! $this->fresh($path)) {
            try {
                $this->slot();
                $res = Http::timeout(40)->retry(2, 1500, throw: false)->withHeaders(['User-Agent' => MapData::USER_AGENT])->get(sprintf(self::VECTOR, 'RUIAN', 12), [
                    'geometry' => sprintf('%.6f,%.6f', $lon, $lat), 'geometryType' => 'esriGeometryPoint', 'inSR' => 4326, 'outSR' => 3857, 'spatialRel' => 'esriSpatialRelIntersects',
                    'outFields' => 'kod,nazev', 'returnGeometry' => 'true', 'maxAllowableOffset' => 5, 'f' => 'json',
                ]);
            } catch (\Throwable) {
                return null;
            }
            $f = $res->ok() ? ($res->json('features')[0] ?? null) : null;
            if (! is_array($f) || empty($f['geometry']['rings'])) {
                return null;
            }
            self::put($path, (string) json_encode(['code' => (int) ($f['attributes']['kod'] ?? 0), 'name' => (string) ($f['attributes']['nazev'] ?? ''), 'rings' => $f['geometry']['rings']], JSON_UNESCAPED_UNICODE));
        }

        return json_decode((string) file_get_contents($path), true) ?: null;
    }

    /**
     * Where the buildings of a municipality stand (the register's definition points of buildings inside its outline),
     * Web Mercator: what "the built-up part" of a village is found by.
     *
     * @param  array{code: int, name: string, rings: array}  $obec
     * @return list<array{0: float, 1: float}>
     *
     * @throws MapDataUnavailable
     */
    public function buildingPoints(array $obec): array
    {
        $path = MapData::root().'/cuzk/obec/points_'.(int) $obec['code'].'.json';
        if (! $this->fresh($path)) {
            $points = [];
            $this->slot();
            try {
                // the layer gives up to a million records at once: one question, no pages
                $res = Http::timeout(120)->retry(2, 1500, throw: false)->withHeaders(['User-Agent' => MapData::USER_AGENT])->asForm()->post(sprintf(self::VECTOR, 'RUIAN', 2), [
                    'geometry' => (string) json_encode(['rings' => $obec['rings'], 'spatialReference' => ['wkid' => 3857]]), 'geometryType' => 'esriGeometryPolygon', 'inSR' => 3857, 'outSR' => 3857,
                    'spatialRel' => 'esriSpatialRelIntersects', 'outFields' => 'objectid', 'returnGeometry' => 'true', 'f' => 'json',
                ]);
            } catch (\Throwable $e) {
                throw new MapDataUnavailable('cuzk_down', 'building points: '.mb_substr($e->getMessage(), 0, 80));
            }
            $got = $res->ok() ? $res->json('features') : null;
            if (! is_array($got)) {
                throw new MapDataUnavailable('cuzk_down', 'building points: '.$res->status().' '.mb_substr(trim(strip_tags($res->body())), 0, 80));
            }
            foreach ($got as $f) {
                if (isset($f['geometry']['x'], $f['geometry']['y'])) {
                    $points[] = [round((float) $f['geometry']['x'], 1), round((float) $f['geometry']['y'], 1)];
                }
            }
            if (! $points) {
                return [];
            }
            self::put($path, (string) json_encode($points));
        }

        return json_decode((string) file_get_contents($path), true) ?: [];
    }

    /**
     * The aerial photograph of any rectangle in Web Mercator as one JPEG, `$w` × `$h` pixels (a composition's picture).
     *
     * @throws MapDataUnavailable
     */
    public function aerialOfBox(array $box, int $w, int $h): string
    {
        $path = MapData::root().'/cuzk/area/'.sha1(sprintf('%.1f|%.1f|%.1f|%.1f|%d|%d', $box[0], $box[1], $box[2], $box[3], $w, $h)).'.jpg';
        if (! $this->fresh($path)) {
            self::put($path, $this->photo($box, $w, $h));
        }

        return $path;
    }

    private function dir(float $lat, float $lon, int $sideM): string
    {
        return MapData::root().'/cuzk/'.sha1(sprintf('%.6f|%.6f|%d', $lat, $lon, $sideM));
    }

    /**
     * A picture of the window in tiles of at most TILE pixels: [{path, x, y, w, h}] in the picture's own pixels.
     *
     * @param  callable(array{0: float, 1: float, 2: float, 3: float}, int, int): string  $fetch  the bytes of one tile
     * @return list<array{path: string, x: int, y: int, w: int, h: int}>
     */
    private function tiles(string $dir, string $name, array $box, int $px, callable $fetch, string $ext): array
    {
        [$x0, $y0, $x1, $y1] = $box;
        $tiles = [];
        for ($ty = 0; $ty < $px; $ty += self::TILE) {
            for ($tx = 0; $tx < $px; $tx += self::TILE) {
                $w = min(self::TILE, $px - $tx);
                $h = min(self::TILE, $px - $ty);
                $path = sprintf('%s/%s_%d_%d_%d.%s', $dir, $name, $px, $tx, $ty, $ext);
                if (! $this->fresh($path)) {
                    $b = [$x0 + ($x1 - $x0) * $tx / $px, $y1 - ($y1 - $y0) * ($ty + $h) / $px, $x0 + ($x1 - $x0) * ($tx + $w) / $px, $y1 - ($y1 - $y0) * $ty / $px];
                    self::put($path, $fetch($b, $w, $h));
                }
                $tiles[] = ['path' => str_replace('\\', '/', $path), 'x' => $tx, 'y' => $ty, 'w' => $w, 'h' => $h];
            }
        }

        return $tiles;
    }

    private function heights(string $service, array $box, int $w, int $h): string
    {
        return $this->image(sprintf(self::IMAGE, $service), [
            'bbox' => implode(',', array_map(fn ($v) => sprintf('%.4f', $v), $box)), 'bboxSR' => 3857, 'imageSR' => 3857, 'size' => $w.','.$h,
            'format' => 'tiff', 'pixelType' => 'F32', 'interpolation' => 'RSP_BilinearInterpolation', 'f' => 'image',
        ], $service, "II*\0");
    }

    private function photo(array $box, int $w, int $h): string
    {
        return $this->image(self::PHOTO, [
            'bbox' => implode(',', array_map(fn ($v) => sprintf('%.4f', $v), $box)), 'bboxSR' => 3857, 'imageSR' => 3857, 'size' => $w.','.$h, 'format' => 'jpg', 'f' => 'image',
        ], 'ortofoto', "\xFF\xD8");
    }

    /** One picture; anything that is not the picture asked for (an error page, a JSON refusal) is the service down. */
    private function image(string $url, array $query, string $what, string $magic): string
    {
        $this->slot();
        try {
            $res = Http::timeout(120)->retry(2, 1500, throw: false)->withHeaders(['User-Agent' => MapData::USER_AGENT])->get($url, $query);
        } catch (\Throwable $e) {
            throw new MapDataUnavailable('cuzk_down', $what.': '.mb_substr($e->getMessage(), 0, 80));
        }
        $body = $res->body();
        if (! $res->ok() || ! str_starts_with($body, $magic)) {
            throw new MapDataUnavailable('cuzk_down', $what.': '.$res->status().' '.mb_substr(trim(strip_tags($body)), 0, 80));
        }

        return $body;
    }

    /** The features of one layer inside the window, as one GeoJSON file (pages of a thousand joined); with `$fields` each keeps those attributes. */
    private function layer(string $dir, string $name, string $service, int $layer, array $box, string $fields = ''): string
    {
        $path = $dir.'/'.$name.($fields !== '' ? '.a' : '').'.json';
        if ($this->fresh($path)) {
            return str_replace('\\', '/', $path);
        }
        $features = [];
        for ($offset = 0; $offset < 20000;) {
            $this->slot();
            try {
                $res = Http::timeout(90)->retry(2, 1500, throw: false)->withHeaders(['User-Agent' => MapData::USER_AGENT])->get(sprintf(self::VECTOR, $service, $layer), [
                    'where' => '1=1', 'geometry' => implode(',', array_map(fn ($v) => sprintf('%.4f', $v), $box)), 'geometryType' => 'esriGeometryEnvelope', 'inSR' => 3857, 'outSR' => 4326,
                    'spatialRel' => 'esriSpatialRelIntersects', 'outFields' => $fields !== '' ? 'objectid,'.$fields : 'objectid', 'returnGeometry' => 'true', 'geometryPrecision' => 7, 'f' => 'geojson',
                    'resultOffset' => $offset, 'resultRecordCount' => 1000,
                ]);
            } catch (\Throwable $e) {
                throw new MapDataUnavailable('cuzk_down', $name.': '.mb_substr($e->getMessage(), 0, 80));
            }
            $got = $res->ok() ? $res->json('features') : null;
            if (! is_array($got)) {
                throw new MapDataUnavailable('cuzk_down', $name.': '.$res->status().' '.mb_substr(trim(strip_tags($res->body())), 0, 80));
            }
            foreach ($got as $f) {
                $features[] = ['type' => 'Feature', 'geometry' => $f['geometry'] ?? null] + ($fields !== '' ? ['properties' => array_intersect_key((array) ($f['properties'] ?? []), array_flip(explode(',', $fields)))] : []);
            }
            $offset += count($got);
            if (count($got) < 1000) {
                break;
            }
        }
        self::put($path, (string) json_encode(['type' => 'FeatureCollection', 'features' => $features]));

        return str_replace('\\', '/', $path);
    }

    /** One request at a time at the survey's servers: waits for a free slot, gives up after a while. */
    private function slot(): void
    {
        for ($i = 0; $i < 40; $i++) {
            if (RateLimiter::attempt('map:cuzk', 4, fn () => true, 1)) {
                return;
            }
            usleep(250_000);
        }
        throw new MapDataUnavailable('busy', 'map:cuzk');
    }

    private function fresh(string $path): bool
    {
        return is_file($path) && filesize($path) > 0 && filemtime($path) > time() - MapData::KEEP_DAYS * 86400;
    }

    private static function put(string $path, string $body): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path.'.tmp', $body);
        File::move($path.'.tmp', $path);
    }
}
