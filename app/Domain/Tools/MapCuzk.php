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
 *             (buildings incl. barns), 105 (sheds), 79/80/84/83 (roads, streets, tracks), 93 (streams), 132 (water)
 *   address   …/RUIAN/MapServer/1 (address points: `adresa`, `cislodomovni`, `psc`)
 *
 * One request at a time from the whole application (a slot, like Overpass), a User-Agent that names us, answers kept
 * 30 days under storage/app/maps/cuzk/<sha1 of the window>. Tests never come here: Http::fake().
 */
final class MapCuzk
{
    public const IMAGE = 'https://ags.cuzk.cz/arcgis2/rest/services/%s/ImageServer/exportImage';

    public const PHOTO = 'https://ags.cuzk.cz/arcgis1/rest/services/ORTOFOTO/MapServer/export';

    public const VECTOR = 'https://ags.cuzk.cz/arcgis/rest/services/%s/MapServer/%d/query';

    public const ATTRIBUTION = '© ČÚZK';

    /** metres a pixel of the measured heights */
    public const PX = 0.5;

    /** the largest picture asked for in one request, pixels a side (the services allow 4096) */
    public const TILE = 2048;

    /** the vector layers of a window: name → [service, layer] */
    public const LAYERS = [
        'ruian' => ['RUIAN', 3], 'buildings' => ['ZABAGED_POLOHOPIS', 99], 'sheds' => ['ZABAGED_POLOHOPIS', 105],
        'road_79' => ['ZABAGED_POLOHOPIS', 79], 'road_80' => ['ZABAGED_POLOHOPIS', 80], 'road_84' => ['ZABAGED_POLOHOPIS', 84], 'road_83' => ['ZABAGED_POLOHOPIS', 83],
        'streams' => ['ZABAGED_POLOHOPIS', 93], 'water' => ['ZABAGED_POLOHOPIS', 132],
    ];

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
        $dir = $this->dir($lat, $lon, $sideM);
        $n = (int) round($sideM / self::PX);
        $box = self::window($lat, $lon, $sideM);
        $stage && $stage('heights');
        $dmp = $this->tiles($dir, 'dmp', $box, $n, fn (array $b, int $w, int $h) => $this->heights('dmp', $b, $w, $h), 'tif');
        $dmr = $this->tiles($dir, 'dmr', $box, $n, fn (array $b, int $w, int $h) => $this->heights('dmr5g', $b, $w, $h), 'tif');
        $stage && $stage('photo');
        $photoPx = min(2 * $n, 4000);
        $photo = $this->tiles($dir, 'orto', $box, $photoPx, fn (array $b, int $w, int $h) => $this->photo($b, $w, $h), 'jpg');
        $stage && $stage('outlines');
        $layers = [];
        foreach (self::LAYERS as $name => [$service, $layer]) {
            $layers[$name] = $this->layer($dir, $name, $service, $layer, $box);
        }

        return [
            'center' => [$lat, $lon], 'side_m' => $sideM, 'raster_px' => $n, 'dmp' => $dmp, 'dmr' => $dmr, 'orto' => ['px' => $photoPx, 'tiles' => $photo],
            'layers' => [
                'ruian' => $layers['ruian'], 'buildings' => $layers['buildings'], 'sheds' => $layers['sheds'],
                'roads' => ['79' => $layers['road_79'], '80' => $layers['road_80'], '84' => $layers['road_84'], '83' => $layers['road_83']],
                'streams' => $layers['streams'], 'water' => $layers['water'],
            ],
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
        if (! preg_match('/(?<![\d.,])(\d{1,4})(?:\/\d+[a-z]?)?(?![\d.,])/u', $q, $m)) {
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

    /** The features of one layer inside the window, as one GeoJSON file (pages of a thousand joined). */
    private function layer(string $dir, string $name, string $service, int $layer, array $box): string
    {
        $path = $dir.'/'.$name.'.json';
        if ($this->fresh($path)) {
            return str_replace('\\', '/', $path);
        }
        $features = [];
        for ($offset = 0; $offset < 20000;) {
            $this->slot();
            try {
                $res = Http::timeout(90)->retry(2, 1500, throw: false)->withHeaders(['User-Agent' => MapData::USER_AGENT])->get(sprintf(self::VECTOR, $service, $layer), [
                    'where' => '1=1', 'geometry' => implode(',', array_map(fn ($v) => sprintf('%.4f', $v), $box)), 'geometryType' => 'esriGeometryEnvelope', 'inSR' => 3857, 'outSR' => 4326,
                    'spatialRel' => 'esriSpatialRelIntersects', 'outFields' => 'objectid', 'returnGeometry' => 'true', 'geometryPrecision' => 7, 'f' => 'geojson',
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
                $features[] = ['type' => 'Feature', 'geometry' => $f['geometry'] ?? null];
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
