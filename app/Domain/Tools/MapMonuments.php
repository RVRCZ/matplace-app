<?php

namespace App\Domain\Tools;

use App\Engines\DTO\GenerationHandle;
use App\Engines\DTO\GenerationOptions;
use App\Engines\Generator\TripoGenerator;
use App\Engines\Repair\PythonTool;
use App\Support\AiUsage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Monuments of a place from measurements (docs/W.md section 10): churches, towers, columns… that have a Wikidata item
 * with a photograph get a 3D model of their own, laid on the real footprint by engines/python/map_measured.py.
 *
 *   which     OpenStreetMap through Overpass (the map tool's servers and manners): elements of the window with a
 *             `wikidata` tag that are a place of worship, a castle, a tower, a monument, a column…
 *   notable   Wikidata: the item's photograph (P18) and the number of its Wikipedia articles (the most notable first)
 *   model     the Commons photograph → Gemini draws the building alone as a clean clay model → Tripo makes the
 *             geometry of that picture (40 credits) → mesh_tool.py normalize (100 mm, closed)
 *   library   storage/app/maps/monuments/<Wikidata id>/model.stl + meta.json: a monument is made once, for every
 *             map of every visitor; one that failed is not tried again for `retry_days`
 *
 * Caps: `per_map` new models for one map, `per_day` for the whole site (config/maps.php); a model that is not ready
 * within `wait` seconds is collected by the next map of the place (pending.json keeps the task). Whatever fails, the
 * monument keeps its measured roof: a map never fails because of a monument. Every generation is booked in ai_calls
 * (the picture here, the model by TripoGenerator). Never Google Maps, Street View or Google's 3D as a source.
 */
class MapMonuments
{
    public const WIKIDATA = 'https://www.wikidata.org/w/api.php';

    public const COMMONS = 'https://commons.wikimedia.org/wiki/Special:FilePath/';

    /** for tests: fn (array $landmark, string $dir): ?string — makes model.stl in $dir without any service, null = failed */
    public static $makeUsing = null;

    public const COMMONS_API = 'https://commons.wikimedia.org/w/api.php';

    /**
     * How much a landmark is worth a model (6 Dec 2026, Roman: "generátor památek má brát dominanty, ne křížky"): the
     * cathedrals and churches, castles, town halls and towers of a place first, a wayside cross last. By what OpenStreetMap
     * calls it (what()) and, when Wikidata says more, by its class (P31).
     */
    public const RANK = ['a cathedral' => 5, 'a church' => 4, 'a castle' => 4, 'a town hall' => 4, 'a tower' => 4, 'a city gate' => 4, 'a synagogue' => 4,
        'a water tower' => 3, 'a lighthouse' => 3, 'a windmill' => 3, 'a historic building' => 2, 'a chapel' => 2, 'a monumental column' => 2, 'a monument' => 1, 'a wayside shrine' => 0];

    /** Wikidata classes (P31) of a dominant: cathedral, Catholic cathedral, basilica, minor basilica; church building, town hall, tower, bell tower, castle, synagogue, monastery, city gate */
    public const RANK_CLASSES = ['Q2977' => 5, 'Q56242215' => 5, 'Q163687' => 5, 'Q120560' => 5, 'Q16970' => 4, 'Q543654' => 4, 'Q25550691' => 4, 'Q12518' => 4, 'Q200334' => 4,
        'Q23413' => 4, 'Q34627' => 4, 'Q44613' => 4, 'Q82117' => 4];

    /** the Wikipedias whose article picture (the infobox's, chosen by people) is asked for when Wikidata's photograph is not free, in this order */
    public const WIKIS = ['cs', 'en', 'de', 'pl'];

    /**
     * What a photograph to make a model after must not be (its title and its Commons categories): inside, a detail, a view
     * from the building, a drawing, a postcard or an old print, a night, a model of it.
     */
    public const NOT_THE_BUILDING = '/interi|inside|detail|organ|varhan|altar|oltář|window|\bokn[oa]\b|plaque|deska|\bnave\b|\bloď\b|bells?\b|zvon|views? from|blick vom|pohled z|widok z|výhled|tomb|hrob|statue|socha|sculpt|portal|portál|door|dveř|ceiling|strop|fresco|fresk|painting|obraz|drawing|kresb|\bmaps?\b|mapa|plán|\bplan\b|sketch|coat of arms|\berb\b|stamp|známk|logo|ambulance|christmas|vánoc|demonstra|truck|engraving|rytin|litho|night|\bnoc\b|clock|orloj|crypt|krypt|choir|pulpit|kazatel|relief|epita|grave|model|mini-europe|postcard|ansichtskarte|pohlednic/iu';

    /** an old print in a title (a year before 1900: an engraving, a drawing; an old photograph is told by its category, not its title) */
    public const OLD_PRINT = '/\b1[5-8]\d\d\b/';

    public function __construct(private readonly PythonTool $python) {}

    public static function root(): string
    {
        return MapData::root().'/monuments';
    }

    /**
     * A monument of the library is approved when it is made ("Generovat automaticky. V adminu nové památky mít jako
     * schválené", Roman, 7 Dec 2026); the admin may reject it (/admin/farm/monuments): a rejected one is laid on no map and
     * is not generated again, until it is let back. Kept in its meta.json, a model without the field is approved.
     */
    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** What the library knows of a monument (its meta.json), [] when nothing. */
    public static function metaOf(string $qid): array
    {
        $path = self::root().'/'.$qid.'/meta.json';
        $meta = preg_match('/^Q\d+$/', $qid) && is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($meta) ? $meta : [];
    }

    /** Was the monument rejected in the admin? */
    public static function rejected(string $qid): bool
    {
        return (self::metaOf($qid)['status'] ?? self::APPROVED) === self::REJECTED;
    }

    /** Approves or rejects a monument of the library (its meta.json; every other field stays). */
    public static function setStatus(string $qid, string $status, ?string $by = null): void
    {
        if (! preg_match('/^Q\d+$/', $qid) || ! in_array($status, [self::APPROVED, self::REJECTED], true) || ! is_dir(self::root().'/'.$qid)) {
            throw new \InvalidArgumentException('no such monument: '.$qid);
        }
        $meta = ['status' => $status, 'status_at' => now()->toIso8601String(), 'status_by' => $by] + self::metaOf($qid) + ['id' => $qid];
        File::put(self::root().'/'.$qid.'/meta.json', (string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    /**
     * Every monument of the library for the admin, the newest first: {id, meta, status, made_at, bytes, triangles, files}.
     * Whatever the meta.json lacks (the first models were put in by hand) is left out, the status is then approved.
     *
     * @return list<array<string, mixed>>
     */
    public static function library(): array
    {
        $rows = [];
        foreach (is_dir(self::root()) ? File::directories(self::root()) : [] as $dir) {
            $qid = basename($dir);
            if (! preg_match('/^Q\d+$/', $qid) || ! is_file($dir.'/model.stl')) {
                continue;
            }
            $meta = self::metaOf($qid);
            $head = (string) @file_get_contents($dir.'/model.stl', false, null, 0, 84);
            $triangles = strlen($head) === 84 && ! str_starts_with(ltrim($head), 'solid') ? (int) unpack('V', $head, 80)[1] : null;
            $made = $meta['made_at'] ?? $meta['kept_at'] ?? null;
            $rows[] = ['id' => $qid, 'meta' => $meta, 'status' => ($meta['status'] ?? self::APPROVED) === self::REJECTED ? self::REJECTED : self::APPROVED,
                'made_at' => is_string($made) ? $made : date(DATE_ATOM, (int) filemtime($dir.'/model.stl')), 'bytes' => (int) filesize($dir.'/model.stl'), 'triangles' => $triangles,
                'files' => array_values(array_filter(['photo.jpg', 'concept.png'], fn (string $f) => is_file($dir.'/'.$f)))];
        }
        usort($rows, fn ($a, $b) => strcmp((string) $b['made_at'], (string) $a['made_at']));

        return $rows;
    }

    /** The model of a monument in the library, or null. */
    public static function modelOf(string $qid): ?string
    {
        $path = self::root().'/'.$qid.'/model.stl';

        return preg_match('/^Q\d+$/', $qid) && is_file($path) && filesize($path) > 1000 ? str_replace('\\', '/', $path) : null;
    }

    /**
     * Puts a ready model into the library (an STL standing on z = 0, as mesh_tool.py normalize writes it): the way the
     * first models, made by hand, got there, and what a generation ends with.
     *
     * @param  array<string, mixed>  $meta  name, kind, source…
     */
    public static function keep(string $qid, string $stl, array $meta = []): string
    {
        $dir = self::root().'/'.$qid;
        File::ensureDirectoryExists($dir);
        File::copy($stl, $dir.'/model.stl');
        // a monument is approved as it is made (Roman, 7 Dec 2026); the admin may reject it later
        File::put($dir.'/meta.json', (string) json_encode($meta + ['id' => $qid, 'kept_at' => now()->toIso8601String(), 'status' => self::APPROVED], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        @unlink($dir.'/pending.json');
        @unlink($dir.'/failed.json');

        return str_replace('\\', '/', $dir.'/model.stl');
    }

    /**
     * The monuments of a window that have a model: those of the library, and up to `per_map` new ones made now.
     *
     * @param  array{subject_type?: string, subject_id?: int, user_id?: int, session_id?: int}  $context  who the calls are booked on
     * @return array{models: list<array<string, mixed>>, report: list<array<string, mixed>>} models: the `monuments` of map_measured.py
     */
    public function forWindow(float $lat, float $lon, int $sideM, ?callable $stage = null, array $context = [], float $mmPerM = 0.0): array
    {
        if (! config('maps.monuments.enabled', true)) {
            return ['models' => [], 'report' => []];
        }
        try {
            $landmarks = $this->landmarks($lat, $lon, $sideM);
        } catch (\Throwable $e) {
            Log::warning('Map monuments: the list of landmarks failed', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return ['models' => [], 'report' => [['skipped' => 'landmarks_down']]];
        }
        $models = [];
        $report = [];
        $missing = [];
        foreach ($landmarks as $l) {
            if (self::rejected((string) $l['id'])) {
                // rejected in the admin: laid on no map and not made again, the measured roof (a measured tower) stays
                $report[] = ['id' => $l['id'], 'name' => $l['name'], 'skipped' => 'rejected'];

                continue;
            }
            if ($stl = self::modelOf($l['id'])) {
                $credit = self::creditOf($l['id']);
                if ($credit && (empty($credit['derivatives']) || ! self::free((string) ($credit['licence'] ?? '')))) {
                    // made after a photograph whose licence does not allow reworking, or asks that the licence be passed
                    // on (share-alike; the stored verdict may be older than that rule): the measured roof stays
                    $report[] = ['id' => $l['id'], 'name' => $l['name'], 'from' => 'library', 'skipped' => 'licence'];

                    continue;
                }
                $models[] = self::known($l) + ['stl' => $stl] + ($credit ? ['credit' => $credit] : []);
                $report[] = ['id' => $l['id'], 'name' => $l['name'], 'from' => 'library'] + ($credit ? ['credit' => $credit] : []);
            } else {
                $missing[] = $l;
            }
        }
        $most = max(0, (int) config('maps.monuments.per_map', 2));
        if ($missing && $most > 0) {
            try {
                $candidates = $this->notable($missing, $mmPerM);
            } catch (\Throwable $e) {
                // Wikidata or Commons does not answer: no new model this time, the measured roofs stay
                Log::warning('Map monuments: the photographs could not be looked up', ['error' => mb_substr($e->getMessage(), 0, 200)]);
                $candidates = [];
            }
            // nothing that would be smaller on the plate than a nozzle shows well is generated (a wayside cross: 2 mm at 1 : 2 800)
            $least = (float) config('maps.monuments.least_mm', 5.0);
            foreach ($candidates as $i => $c) {
                if ($c['plate_mm'] < $least) {
                    $report[] = ['id' => $c['id'], 'name' => $c['name'], 'skipped' => 'small', 'plate_mm' => round($c['plate_mm'], 1)];
                    unset($candidates[$i]);
                }
            }
            foreach ($this->make(array_values($candidates), $most, $stage, $context) as $made) {
                $report[] = array_diff_key($made, ['landmark' => 1, 'stl' => 1]);
                if (! empty($made['stl'])) {
                    $models[] = array_diff_key($made['landmark'], ['photos' => 1]) + ['stl' => $made['stl']];
                }
            }
        }

        return ['models' => $models, 'report' => $report];
    }

    /**
     * The landmarks of a window: OpenStreetMap elements with a Wikidata item that are a single structure worth a
     * model. A building (a way or a relation with `building`) is laid on its footprint; anything else stands on its
     * point, as wide as OpenStreetMap draws it (a column mapped as a point: 6 m).
     *
     * @return list<array{id: string, name: string, lat: float, lon: float, kind: string, size_m: float, height_m: ?float, what: string}>
     */
    public function landmarks(float $lat, float $lon, int $sideM): array
    {
        [$south, $west, $north, $east] = MapData::bbox($lat, $lon, $sideM);
        $path = MapData::root().'/osm/'.sha1(sprintf('%.5f|%.5f|%d|landmarks', $lat, $lon, $sideM)).'.json';
        if (! (is_file($path) && filemtime($path) > time() - MapData::KEEP_DAYS * 86400)) {
            $bbox = sprintf('%.6f,%.6f,%.6f,%.6f', $south, $west, $north, $east);
            $query = '[out:json][timeout:40];('
                .'nwr["wikidata"]["amenity"="place_of_worship"]('.$bbox.');'
                .'nwr["wikidata"]["amenity"="townhall"]('.$bbox.');'
                .'nwr["wikidata"]["historic"~"^(monument|memorial|castle|church|chapel|monastery|city_gate|tower|fort|wayside_shrine|wayside_cross|building|manor)$"]('.$bbox.');'
                .'nwr["wikidata"]["man_made"~"^(tower|obelisk|column|lighthouse|water_tower|windmill)$"]('.$bbox.');'
                .'nwr["wikidata"]["building"~"^(church|cathedral|chapel|synagogue|mosque|temple|castle|tower|basilica|monastery)$"]('.$bbox.');'
                .');out tags center bb;';
            $doc = null;
            $failed = '';
            foreach (MapData::OVERPASS as $server) {
                for ($i = 0; $i < 8 && ! RateLimiter::attempt('map:overpass', 1, fn () => true, 3); $i++) {
                    usleep(1_100_000);
                }
                try {
                    $res = Http::timeout(60)->withHeaders(['User-Agent' => MapData::USER_AGENT])->asForm()->post($server, ['data' => $query]);
                } catch (\Throwable $e) {
                    $failed .= parse_url($server, PHP_URL_HOST).': '.mb_substr($e->getMessage(), 0, 60).'; ';

                    continue;
                }
                $got = $res->ok() ? json_decode($res->body(), true) : null;
                if (is_array($got) && isset($got['elements']) && ! (empty($got['elements']) && isset($got['remark']))) {
                    $doc = $res->body();
                    break;
                }
                $failed .= parse_url($server, PHP_URL_HOST).': '.$res->status().'; ';
            }
            if ($doc === null) {
                throw new MapDataUnavailable('osm_down', rtrim($failed, '; '));
            }
            File::ensureDirectoryExists(dirname($path));
            File::put($path, $doc);
        }
        $out = [];
        foreach ((array) (json_decode((string) file_get_contents($path), true)['elements'] ?? []) as $e) {
            $tags = (array) ($e['tags'] ?? []);
            $qid = (string) ($tags['wikidata'] ?? '');
            $b = $e['bounds'] ?? null;
            $at = $e['type'] === 'node' ? $e : ($e['center'] ?? ($b ? ['lat' => ($b['minlat'] + $b['maxlat']) / 2, 'lon' => ($b['minlon'] + $b['maxlon']) / 2] : null));
            if (! preg_match('/^Q\d+$/', $qid) || ! isset($at['lat'], $at['lon']) || isset($out[$qid])) {
                continue;
            }
            // a memorial is worth a model when it is a structure (a column, an obelisk): a plaque, a bust or a statue of a
            // man is two millimetres on the plate and forty credits
            if (($tags['historic'] ?? '') === 'memorial' && ! in_array($tags['memorial'] ?? '', ['column', 'obelisk'], true) && ! isset($tags['man_made']) && ! isset($tags['building'])) {
                continue;
            }
            // strictly inside the window: a church cut by the rim would be laid half off the plate
            if ($at['lat'] <= $south || $at['lat'] >= $north || $at['lon'] <= $west || $at['lon'] >= $east) {
                continue;
            }
            $size = 6.0;
            if ($b) {
                $size = max(($b['maxlat'] - $b['minlat']) * 111320.0, ($b['maxlon'] - $b['minlon']) * 111320.0 * cos(deg2rad((float) $at['lat'])));
            }
            // a building is laid on its footprint; a small structure (a column drawn as a little building) stands on its point
            $building = $e['type'] !== 'node' && isset($tags['building']) && $tags['building'] !== 'no' && $size >= 12.0;
            $height = isset($tags['height']) && is_numeric(str_replace([' m', ','], ['', '.'], (string) $tags['height'])) ? (float) str_replace([' m', ','], ['', '.'], (string) $tags['height']) : null;
            $out[$qid] = [
                'id' => $qid, 'name' => mb_substr((string) ($tags['name'] ?? $tags['name:cs'] ?? $qid), 0, 80), 'lat' => round((float) $at['lat'], 7), 'lon' => round((float) $at['lon'], 7),
                'kind' => $building ? 'building' : 'point', 'size_m' => round(max(3.0, min(25.0, $size)), 1), 'height_m' => $building ? null : $height,
                // how large it is in fact (the longer side of its box; a point: 6 m), for its size on the plate (plateMm)
                'extent_m' => round(max(3.0, $size), 1),
                // a building's known height (OpenStreetMap's `height`): the survey's points are too far apart for the tip of a spire
                'top_m' => $building && $height !== null && $height >= 10 && $height <= 250 ? $height : null,
                'what' => self::what($tags),
            ];
        }

        return array_values($out);
    }

    /** What a landmark is, in the words the picture model is told. */
    private static function what(array $tags): string
    {
        $b = (string) ($tags['building'] ?? '');
        $h = (string) ($tags['historic'] ?? '');
        $m = (string) ($tags['man_made'] ?? '');

        return match (true) {
            in_array($b, ['cathedral', 'basilica'], true) => 'a cathedral',
            $b === 'synagogue' || ($tags['religion'] ?? '') === 'jewish' => 'a synagogue',
            $b === 'chapel' || $h === 'chapel' => 'a chapel',
            ($tags['amenity'] ?? '') === 'townhall' => 'a town hall',
            ($tags['amenity'] ?? '') === 'place_of_worship' || in_array($b, ['church', 'monastery'], true) || in_array($h, ['church', 'monastery'], true) => 'a church',
            $b === 'castle' || $h === 'castle' || $h === 'fort' || $h === 'manor' => 'a castle',
            $h === 'city_gate' => 'a city gate',
            $m === 'water_tower' => 'a water tower', $m === 'windmill' => 'a windmill', $m === 'lighthouse' => 'a lighthouse',
            $b === 'tower' || $h === 'tower' || $m === 'tower' => 'a tower',
            $m === 'column' || $m === 'obelisk' || ($tags['memorial'] ?? '') === 'column' => 'a monumental column',
            $h === 'wayside_shrine' || $h === 'wayside_cross' => 'a wayside shrine',
            $h === 'memorial' || $h === 'monument' => 'a monument',
            default => 'a historic building',
        };
    }

    /**
     * The landmarks that have a photograph that may be reworked, the dominants first: by their rank (RANK, RANK_CLASSES: a
     * cathedral, a church, a town hall, a tower before a chapel, a monument and a wayside cross), then by their size on the
     * plate, then by the number of Wikipedia articles. One Wikidata request for all of them, kept 30 days.
     *
     * When Wikidata's photograph (P18) may not be reworked (share-alike, as at Plzeň's cathedral), a dominant big enough on
     * the plate gets one looked for further (betterPhoto: the Wikipedias' article pictures, Commons' photographs of the
     * item), at most `maps.monuments.search_most` of them in one call and only until there are photographs enough for
     * the map's new models (`per_map`) and one more.
     *
     * @param  list<array<string, mixed>>  $landmarks
     * @param  float  $mmPerM  millimetres on the plate a metre of the place (0: not known, nothing is too small)
     * @return list<array<string, mixed>> each with `photo` (the Commons file name), `credit`, `links`, `rank` and `plate_mm`
     */
    public function notable(array $landmarks, float $mmPerM = 0.0): array
    {
        $ids = array_slice(array_column($landmarks, 'id'), 0, 50);
        if (! $ids) {
            return [];
        }
        $key = 'map:wikidata3:'.md5(implode('|', $ids));
        $facts = Cache::get($key);
        if (! is_array($facts)) {
            $res = Http::timeout(40)->retry(2, 800, throw: false)->withHeaders(['User-Agent' => MapData::USER_AGENT])
                ->get(self::WIKIDATA, ['action' => 'wbgetentities', 'ids' => implode('|', $ids), 'props' => 'claims|sitelinks', 'format' => 'json']);
            $facts = [];
            $all = [];
            foreach ((array) ($res->ok() ? $res->json('entities') : []) as $qid => $entity) {
                $values = fn (string $p) => array_values(array_filter(array_map(fn ($c) => $c['mainsnak']['datavalue']['value'] ?? null, (array) ($entity['claims'][$p] ?? []))));
                $photos = array_slice(array_values(array_filter($values('P18'), 'is_string')), 0, 4);
                $all = array_merge($all, $photos);
                // its height (P2048 in metres) and its classes (P31): how large it is on the plate and how much it is worth
                $height = null;
                foreach ($values('P2048') as $v) {
                    if (is_array($v) && str_ends_with((string) ($v['unit'] ?? ''), '/Q11573') && is_numeric($v['amount'] ?? null)) {
                        $height = max($height ?? 0.0, (float) $v['amount']);
                    }
                }
                $wikis = [];
                foreach ((array) ($entity['sitelinks'] ?? []) as $site => $link) {
                    if (preg_match('/^([a-z]{2,3})wiki$/', (string) $site, $m) && in_array($m[1], self::WIKIS, true) && ! empty($link['title'])) {
                        $wikis[$m[1]] = (string) $link['title'];
                    }
                }
                $facts[$qid] = ['photos' => $photos, 'photo' => null, 'credit' => null, 'links' => count((array) ($entity['sitelinks'] ?? [])),
                    'height_m' => $height, 'classes' => array_values(array_filter(array_map(fn ($v) => is_array($v) ? ($v['id'] ?? null) : null, $values('P31')))),
                    'interior' => array_values(array_filter($values('P5775'), 'is_string')), 'category' => (string) (($values('P373')[0] ?? '') ?: ''), 'wikis' => $wikis];
            }
            // whose the photographs are and what their licences allow: the first one that may be reworked and sold is the
            // one the model is made after
            $credits = $this->credits($all);
            foreach ($facts as $qid => $f) {
                foreach ($f['photos'] as $photo) {
                    if (! empty($credits[$photo]['derivatives'])) {
                        $facts[$qid]['photo'] = $photo;
                        $facts[$qid]['credit'] = $credits[$photo];
                        break;
                    }
                }
            }
            // kept only when both services answered: an hour without Commons must not hide the monuments for a month
            if ($res->ok() && (! $all || $credits)) {
                Cache::put($key, $facts, now()->addDays(MapData::KEEP_DAYS));
            }
        }
        $least = (float) config('maps.monuments.least_mm', 5.0);
        $searches = max(0, (int) config('maps.monuments.search_most', 4));
        $enough = max(1, (int) config('maps.monuments.per_map', 2)) + 1;      // photographs enough for a map's new models, and one to spare
        $rows = [];
        foreach ($landmarks as $l) {
            $f = $facts[$l['id']] ?? null;
            if (! $f) {
                continue;
            }
            $rank = self::RANK[$l['what'] ?? ''] ?? 2;
            foreach ($f['classes'] ?? [] as $class) {
                $rank = max($rank, self::RANK_CLASSES[$class] ?? 0);
            }
            $plate = $mmPerM > 0 ? max((float) ($l['extent_m'] ?? $l['size_m'] ?? 6.0), (float) ($l['height_m'] ?? 0), (float) ($l['top_m'] ?? 0), (float) ($f['height_m'] ?? 0)) * $mmPerM : INF;
            $rows[] = [$l, $f, $rank, $plate];
        }
        usort($rows, fn ($a, $b) => [$b[2], $b[3], (int) $b[1]['links']] <=> [$a[2], $a[3], (int) $a[1]['links']]);
        $with = [];
        foreach ($rows as [$l, $f, $rank, $plate]) {
            if (! $f['photo'] && $rank >= 2 && $plate >= $least && $searches > 0 && count($with) < $enough) {
                // a dominant whose photograph may not be reworked: one that may is looked for further
                $searches--;
                try {
                    $better = $this->betterPhoto((string) $l['id'], $f, (string) $l['name']);
                } catch (\Throwable $e) {
                    Log::warning('Map monuments: no further photograph', ['id' => $l['id'], 'error' => mb_substr($e->getMessage(), 0, 160)]);
                    $better = null;
                }
                if ($better) {
                    $f = array_merge($f, $better);
                }
            }
            if ($f['photo']) {
                $with[] = $l + ['photo' => $f['photo'], 'credit' => $f['credit'], 'links' => (int) $f['links'], 'rank' => $rank, 'plate_mm' => $plate]
                    + (isset($f['photo_from']) ? ['photo_from' => $f['photo_from']] : []);
            }
        }

        return $with;
    }

    /**
     * A photograph of the whole building that may be reworked and sold, when Wikidata's may not: {photo, credit, photo_from}
     * or null; the answer (a miss too) is kept 30 days. Looked at, at most WIKIS + 3 requests, 8 thumbnails and 1 more:
     *   - the article picture of the item's Wikipedias (WIKIS: people chose it to show the building), worth most;
     *   - Commons' photographs that depict the item (P180) and those of its category (P373, worth a little more);
     * a free licence (free()), at least 900 px on the shorter side, not a picture of the inside (Wikidata's P5775, words
     * NOT_THE_BUILDING in its title or categories), the larger the better; of the best eight the first that has sky over
     * the building (sky(): a picture of the inside or of a detail has none) is taken, a numbered series that has none is
     * passed over whole.
     *
     * @param  array<string, mixed>  $facts  what notable() knows of the item: wikis, category, interior, photos
     * @return array{photo: string, credit: array<string, mixed>, photo_from: string}|null
     */
    public function betterPhoto(string $qid, array $facts, string $name = ''): ?array
    {
        $key = 'map:photo:'.$qid;
        $kept = Cache::get($key);
        if (is_array($kept)) {
            return ($kept['photo'] ?? null) ? $kept : null;
        }
        $http = fn () => Http::timeout(30)->retry(2, 800, throw: false)->withHeaders(['User-Agent' => MapData::USER_AGENT]);
        $norm = fn (string $f) => str_replace('_', ' ', preg_replace('/^File:/i', '', $f));
        $files = [];                                    // name => worth of where it was found
        foreach ((array) ($facts['wikis'] ?? []) as $wiki => $title) {
            $res = $http()->get('https://'.$wiki.'.wikipedia.org/w/api.php', ['action' => 'query', 'titles' => $title, 'prop' => 'pageprops', 'ppprop' => 'page_image_free', 'format' => 'json']);
            foreach ((array) ($res->ok() ? $res->json('query.pages') : []) as $page) {
                if (! empty($page['pageprops']['page_image_free'])) {
                    $f = $norm((string) $page['pageprops']['page_image_free']);
                    $files[$f] = ($files[$f] ?? 0) + (isset($files[$f]) ? 0.3 : 2.0);
                }
            }
        }
        $info = [];
        $ask = ['action' => 'query', 'prop' => 'imageinfo|categories', 'iiprop' => 'extmetadata|size', 'iiextmetadatafilter' => 'LicenseShortName|UsageTerms', 'clshow' => '!hidden', 'cllimit' => 'max', 'format' => 'json'];
        $read = function ($res, float $worth) use (&$info, &$files, $norm) {
            foreach ((array) ($res->ok() ? $res->json('query.pages') : []) as $page) {
                $i = $page['imageinfo'][0] ?? null;
                if (! is_array($i) || empty($page['title'])) {
                    continue;
                }
                $f = $norm((string) $page['title']);
                $m = (array) ($i['extmetadata'] ?? []);
                $info[$f] = ['licence' => trim(strip_tags((string) ($m['LicenseShortName']['value'] ?? $m['UsageTerms']['value'] ?? ''))), 'w' => (int) ($i['width'] ?? 0), 'h' => (int) ($i['height'] ?? 0),
                    'cats' => implode(' ', array_column((array) ($page['categories'] ?? []), 'title'))];
                $files[$f] = max($files[$f] ?? 0.0, $worth);
            }
        };
        $read($http()->get(self::COMMONS_API, $ask + ['generator' => 'search', 'gsrsearch' => 'haswbstatement:P180='.$qid, 'gsrnamespace' => 6, 'gsrlimit' => 50]), 0.0);
        if (! empty($facts['category'])) {
            $read($http()->get(self::COMMONS_API, $ask + ['generator' => 'categorymembers', 'gcmtitle' => 'Category:'.$facts['category'], 'gcmtype' => 'file', 'gcmlimit' => 50]), 0.8);
        }
        $rest = array_values(array_diff(array_keys($files), array_keys($info)));
        if ($rest) {
            $read($http()->get(self::COMMONS_API, $ask + ['titles' => implode('|', array_map(fn ($f) => 'File:'.$f, array_slice($rest, 0, 40)))]), 0.0);
        }
        $skip = array_map($norm, array_merge((array) ($facts['interior'] ?? []), (array) ($facts['photos'] ?? [])));
        $scored = [];
        foreach ($files as $f => $worth) {
            $i = $info[$f] ?? null;
            if (! $i || in_array($f, $skip, true) || ! self::free($i['licence']) || min($i['w'], $i['h']) < 900
                || ! preg_match('/\.jpe?g$/i', $f) || preg_match(self::NOT_THE_BUILDING, $f.' '.$i['cats']) || preg_match(self::OLD_PRINT, $f)) {
                continue;
            }
            // the larger the better (up to 12 Mpx); a view of the whole town shows the building small (a view of the building
            // itself, its category's name in the view's, does not)
            $town = preg_match('/panoram|skyline|cityscape|aerial/i', $i['cats']) || (preg_match('/views? of/i', $i['cats']) && ($facts['category'] ?? '') !== '' && ! str_contains($i['cats'], (string) $facts['category']));
            $score = $worth + log(min($i['w'] * $i['h'], 12e6)) - ($town ? 1.5 : 0.0);
            foreach (preg_split('/[\s,()]+/u', mb_strtolower($name)) as $word) {
                if (mb_strlen($word) >= 5 && str_contains(mb_strtolower($f), $word)) {
                    $score += 0.6;
                    break;
                }
            }
            $scored[$f] = $score;
        }
        arsort($scored);
        $found = null;
        $looked = 0;
        $series = [];
        foreach (array_keys($scored) as $f) {
            // one of a series that showed no sky (a photographer's pictures of the inside, numbered): the others neither
            $kin = preg_replace('/[\d\s()_.,-]+/u', '', mb_strtolower($f));
            if (isset($series[$kin])) {
                continue;
            }
            if (++$looked > 8) {
                break;
            }
            if (($this->sky($f) ?? 0.0) < 0.6) {
                $series[$kin] = true;
            } else {
                $credit = $this->credits([$f])[$f] ?? null;
                if ($credit && ! empty($credit['derivatives'])) {
                    $found = ['photo' => $f, 'credit' => $credit, 'photo_from' => $files[$f] >= 2.0 ? 'wikipedia' : 'commons'];
                    break;
                }
            }
        }
        Cache::put($key, $found ?? ['photo' => null], now()->addDays(MapData::KEEP_DAYS));

        return $found;
    }

    /**
     * How much of the top eighth of a photograph is sky (blue, or bright and grey under clouds), 0 … 1, from a thumbnail
     * 320 px wide; null when it cannot be had. A photograph of a whole building has sky over it, one of its inside or of a
     * piece of its wall has none.
     */
    public function sky(string $file): ?float
    {
        $res = Http::timeout(30)->retry(2, 800, throw: false)->withHeaders(['User-Agent' => MapData::USER_AGENT])
            ->get(self::COMMONS.rawurlencode(str_replace(' ', '_', $file)), ['width' => 320]);
        $im = $res->ok() ? @imagecreatefromstring($res->body()) : false;
        if (! $im) {
            return null;
        }
        $w = imagesx($im);
        $rows = max(2, intdiv(imagesy($im), 8));
        $all = $sky = 0;
        for ($y = 0; $y < $rows; $y += 2) {
            for ($x = 0; $x < $w; $x += 4) {
                $c = imagecolorsforindex($im, imagecolorat($im, $x, $y));
                [$r, $g, $b] = [$c['red'], $c['green'], $c['blue']];
                $v = max($r, $g, $b);
                $sat = $v ? ($v - min($r, $g, $b)) / $v : 0;
                $all++;
                $sky += (int) (($b > $r + 12 && $b >= $g && $v > 120) || ($v > 185 && $sat < 0.12));
            }
        }
        imagedestroy($im);

        return $all ? $sky / $all : null;
    }

    /**
     * New models, at most `$most`: every one is started (photo → picture → the generator's task), then all are waited
     * for together. A landmark that failed lately, or that another map is making right now, is passed over.
     *
     * @return list<array<string, mixed>> {id, name, from: generated|pending|failed|…, stl?, landmark}
     */
    private function make(array $candidates, int $most, ?callable $stage, array $context): array
    {
        $out = [];
        $running = [];
        $retry = max(1, (int) config('maps.monuments.retry_days', 14)) * 86400;
        foreach ($candidates as $l) {
            if (count($running) + count(array_filter($out, fn ($o) => $o['from'] === 'generated')) >= $most) {
                break;
            }
            $dir = self::root().'/'.$l['id'];
            if (is_file($dir.'/failed.json') && filemtime($dir.'/failed.json') > time() - $retry) {
                continue;
            }
            $lock = Cache::lock('map:monument:'.$l['id'], 900);
            if (! $lock->get()) {
                continue;
            }
            // the day's ceiling is asked first: with nothing allowed the page must not say a monument is being modelled
            $pending = is_file($dir.'/pending.json') ? json_decode((string) file_get_contents($dir.'/pending.json'), true) : null;
            $waiting = is_array($pending) && ! empty($pending['task']) && ($pending['at'] ?? 0) >= time() - 6 * 3600;
            if (! $waiting && ! $this->dayOpen()) {
                $lock->release();
                break;
            }
            $stage && $stage('monument');
            try {
                File::ensureDirectoryExists($dir);
                if (self::$makeUsing) {
                    // a test's maker: counted against the day like a real one
                    if (! $this->dayAllows()) {
                        $lock->release();
                        break;
                    }
                    $stl = (self::$makeUsing)($l, $dir);
                    $out[] = $stl ? ['id' => $l['id'], 'name' => $l['name'], 'from' => 'generated', 'stl' => self::keep($l['id'], $stl, self::meta($l) + self::madeFor($context)), 'landmark' => $l]
                        : $this->failed($l, 'maker');
                    $lock->release();

                    continue;
                }
                // a task paid for by an earlier map that had no time to wait for it: collected first
                $pending = is_file($dir.'/pending.json') ? json_decode((string) file_get_contents($dir.'/pending.json'), true) : null;
                if (! is_array($pending) || empty($pending['task']) || ($pending['at'] ?? 0) < time() - 6 * 3600) {
                    if (! $this->dayAllows()) {
                        $lock->release();
                        break;
                    }
                    $pending = ['task' => $this->start($l, $dir, $context), 'at' => time()];
                    File::put($dir.'/pending.json', (string) json_encode($pending));
                }
                $running[] = ['l' => $l, 'dir' => $dir, 'task' => (string) $pending['task'], 'lock' => $lock, 'context' => $context];
            } catch (\Throwable $e) {
                $out[] = $this->failed($l, mb_substr($e->getMessage(), 0, 160));
                $lock->release();
            }
        }
        // all the tasks together: a model takes two to four minutes whatever the number
        $tripo = $running ? $this->tripo() : null;
        $until = microtime(true) + max(30, (int) config('maps.monuments.wait', 420));
        while ($running && microtime(true) < $until) {
            foreach ($running as $i => $r) {
                try {
                    $status = $tripo->poll(new GenerationHandle('tripo', $r['task']));
                    if (! $status->isFinal()) {
                        continue;
                    }
                    if ($status->state !== $status::DONE || ! $status->meshPath) {
                        throw new \RuntimeException((string) ($status->error ?? 'generator_failed'));
                    }
                    $stl = $r['dir'].'/normalized.stl';
                    File::move($status->meshPath, $r['dir'].'/raw.glb');
                    $n = $this->python->run(['normalize', $r['dir'].'/raw.glb', $stl, '100', '1', 'clean,solid', '{}']);
                    if (empty($n['ok']) || ! is_file($stl)) {
                        throw new \RuntimeException('normalize: '.mb_substr((string) ($n['error'] ?? 'failed'), 0, 120));
                    }
                    $out[] = ['id' => $r['l']['id'], 'name' => $r['l']['name'], 'from' => 'generated', 'stl' => self::keep($r['l']['id'], $stl, self::meta($r['l']) + ['task' => $r['task'], 'credits' => 40] + self::madeFor($r['context'])), 'landmark' => $r['l']];
                    @unlink($stl);
                } catch (\Throwable $e) {
                    $out[] = $this->failed($r['l'], mb_substr($e->getMessage(), 0, 160));
                }
                $r['lock']->release();
                unset($running[$i]);
            }
            if ($running) {
                usleep(6_000_000);
            }
        }
        foreach ($running as $r) {
            // not ready in time: the task stays in pending.json and the next map of the place collects it
            $out[] = ['id' => $r['l']['id'], 'name' => $r['l']['name'], 'from' => 'pending', 'landmark' => $r['l']];
            $r['lock']->release();
        }

        return $out;
    }

    /**
     * The first half of a generation: the Commons photograph, the clay-model picture drawn of it, the generator's
     * task started. Returns the task's id (the model is asked for later).
     */
    private function start(array $l, string $dir, array $context): string
    {
        $photo = $dir.'/photo.jpg';
        $res = Http::timeout(60)->retry(2, 800, throw: false)->withHeaders(['User-Agent' => MapData::USER_AGENT])->get(self::COMMONS.rawurlencode(str_replace(' ', '_', (string) $l['photo'])), ['width' => 1400]);
        if (! $res->ok() || strlen($res->body()) < 2000) {
            throw new \RuntimeException('photo: HTTP '.$res->status());
        }
        File::put($photo, $res->body());
        $picture = $dir.'/concept.png';
        File::put($picture, $this->draw($photo, self::prompt($l), $context));
        $handle = $this->tripo()->fromImage($picture, null, new GenerationOptions(geometryQuality: 'detailed', texture: false));

        return $handle->externalId;
    }

    /** What the picture model is asked: the building alone as a clean clay model, the way a model generator reads best. */
    public static function prompt(array $l): string
    {
        $slim = $l['kind'] === 'point' ? ' Make thin shafts, crosses and statues a little thicker than in reality so the model is sturdy.' : '';

        return 'The attached photograph shows '.$l['what'].' ('.$l['name'].'). Draw this exact structure alone as a clean grey clay architectural scale model on a plain white background, '
            .'seen from the same side but from a slightly raised three-quarter view so that the roofs are visible. Keep its true proportions and every main part: towers and spires, the roofs, '
            .'buttresses, tall windows, steps and pedestals.'.$slim.' The whole structure in the picture, from the ground to its very top. '
            .'No people, no lamps, no trees, no fences, no neighbouring houses, no ground texture, no shadows on the background, no text.';
    }

    /**
     * The picture drawn by Gemini's picture model (generateContent with an image in the answer). A minimal call of
     * its own behind the keys of config/ai.php (`gemini.api_key`, `gemini.base_url`, `gemini.image_model`): the
     * client App\Engines\Ai\GeminiImage lives on the unmerged branch feature/photo-prep; when it is merged, this
     * method becomes one line.
     */
    private function draw(string $photo, string $prompt, array $context): string
    {
        $cfg = (array) config('ai.gemini');
        if (empty($cfg['api_key'])) {
            throw new \RuntimeException('picture: GEMINI_API_KEY is not set');
        }
        $model = (string) (($cfg['image_model'] ?? '') ?: config('maps.monuments.image_model', 'gemini-2.5-flash-image'));
        $started = microtime(true);
        $res = Http::timeout(240)->retry(2, 4000, throw: false)->withHeaders(['x-goog-api-key' => (string) $cfg['api_key']])
            ->post(rtrim((string) ($cfg['base_url'] ?? 'https://generativelanguage.googleapis.com/v1beta'), '/')."/models/{$model}:generateContent", [
                'contents' => [['role' => 'user', 'parts' => [['text' => $prompt], ['inlineData' => ['mimeType' => 'image/jpeg', 'data' => base64_encode((string) file_get_contents($photo))]]]]],
                'generationConfig' => ['responseModalities' => ['TEXT', 'IMAGE'], 'imageConfig' => ['aspectRatio' => '3:4']],
            ]);
        if (! $res->ok()) {
            throw new \RuntimeException('picture: HTTP '.$res->status().' '.mb_substr((string) ($res->json('error.message') ?? ''), 0, 100));
        }
        $usage = (array) $res->json('usageMetadata');
        AiUsage::record('map_monument', $model, ['input_tokens' => (int) ($usage['promptTokenCount'] ?? 0), 'output_tokens' => (int) ($usage['candidatesTokenCount'] ?? 0)], (int) round((microtime(true) - $started) * 1000), $context);
        foreach ((array) $res->json('candidates.0.content.parts') as $part) {
            $data = $part['inlineData']['data'] ?? $part['inline_data']['data'] ?? null;
            $bytes = is_string($data) ? base64_decode($data, true) : false;
            if ($bytes !== false && strlen($bytes) > 500) {
                return $bytes;
            }
        }
        throw new \RuntimeException('picture: none in the answer ('.mb_substr((string) $res->json('candidates.0.finishReason'), 0, 40).')');
    }

    private function tripo(): TripoGenerator
    {
        return new TripoGenerator((array) config('ai.tripo'));
    }

    /** One more new model today? Counts it when yes. */
    /** Is a new model still allowed today? Asks only; dayAllows() takes one of the day's models. */
    private function dayOpen(): bool
    {
        $most = (int) config('maps.monuments.per_day', 6);

        return $most > 0 && (int) Cache::get('map:monuments:day:'.now()->toDateString(), 0) < $most;
    }

    private function dayAllows(): bool
    {
        $most = (int) config('maps.monuments.per_day', 6);
        $key = 'map:monuments:day:'.now()->toDateString();
        if ((int) Cache::get($key, 0) >= $most) {
            return false;
        }
        Cache::add($key, 0, now()->addDay());
        Cache::increment($key);

        return true;
    }

    private function failed(array $l, string $why): array
    {
        $dir = self::root().'/'.$l['id'];
        File::ensureDirectoryExists($dir);
        File::put($dir.'/failed.json', (string) json_encode(['why' => $why, 'at' => now()->toIso8601String()]));
        @unlink($dir.'/pending.json');
        Log::warning('Map monument failed', ['id' => $l['id'], 'why' => $why]);

        return ['id' => $l['id'], 'name' => $l['name'], 'from' => 'failed', 'why' => $why, 'landmark' => $l];
    }

    /** When and for which map a monument was made: shown in the admin (the file of the map, the visitor). */
    private static function madeFor(array $context): array
    {
        $for = array_filter(array_intersect_key($context, array_flip(['subject_type', 'subject_id', 'user_id', 'session_id'])));

        return ['made_at' => now()->toIso8601String()] + ($for ? ['made_for' => $for] : []);
    }

    private static function meta(array $l): array
    {
        return array_intersect_key($l, array_flip(['name', 'kind', 'what', 'photo', 'credit', 'links', 'lat', 'lon', 'photo_from', 'rank'])) + ['source' => 'Wikimedia Commons photograph → Gemini picture → Tripo model'];
    }

    /**
     * Whose the photographs of Wikimedia Commons are and what may be done with them (one request for up to 40 files):
     * file name → {author, licence, licence_url, url, derivatives}. `derivatives` says the licence allows a reworked
     * piece that is sold with no share-alike duty (CC0, public domain, CC BY: free()); a file the service does not describe is left out.
     *
     * @param  list<string>  $files  Commons file names as Wikidata gives them
     * @return array<string, array{author: string, licence: string, licence_url: string, url: string, derivatives: bool}>
     */
    public function credits(array $files): array
    {
        $out = [];
        $plain = fn (string $s) => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5)));
        $same = fn (string $s) => mb_strtolower(str_replace('_', ' ', $s));
        foreach (array_chunk(array_values(array_unique($files)), 40) as $chunk) {
            $res = Http::timeout(40)->retry(2, 800, throw: false)->withHeaders(['User-Agent' => MapData::USER_AGENT])->get(self::COMMONS_API, [
                'action' => 'query', 'titles' => implode('|', array_map(fn (string $f) => 'File:'.$f, $chunk)), 'prop' => 'imageinfo', 'iiprop' => 'extmetadata|url',
                'iiextmetadatafilter' => 'Artist|Credit|LicenseShortName|LicenseUrl|UsageTerms', 'format' => 'json']);
            if (! $res->ok()) {
                continue;
            }
            $asked = [];
            foreach ($chunk as $f) {
                $asked[$same('File:'.$f)] = $f;
            }
            foreach ((array) $res->json('query.normalized') as $n) {
                if (isset($asked[$same((string) ($n['from'] ?? ''))])) {
                    $asked[$same((string) ($n['to'] ?? ''))] = $asked[$same((string) $n['from'])];
                }
            }
            foreach ((array) $res->json('query.pages') as $page) {
                $file = $asked[$same((string) ($page['title'] ?? ''))] ?? null;
                $info = $page['imageinfo'][0] ?? null;
                if ($file === null || ! is_array($info)) {
                    continue;
                }
                $m = (array) ($info['extmetadata'] ?? []);
                $licence = $plain((string) ($m['LicenseShortName']['value'] ?? '')) ?: $plain((string) ($m['UsageTerms']['value'] ?? ''));
                $author = $plain((string) ($m['Artist']['value'] ?? '')) ?: $plain((string) ($m['Credit']['value'] ?? ''));
                $out[$file] = ['author' => mb_substr($author, 0, 120), 'licence' => mb_substr($licence, 0, 60), 'licence_url' => (string) ($m['LicenseUrl']['value'] ?? ''),
                    'url' => (string) ($info['descriptionurl'] ?? ''), 'derivatives' => self::free($licence)];
            }
        }

        return $out;
    }

    /**
     * Does a licence's short name allow a reworked piece that is sold, with no duty to pass the licence on? Only CC0, the
     * public domain and CC BY (attribution alone) do. Share-alike (CC BY-SA, GFDL, the Free Art License) is passed
     * over since round 3 (docs/W.md section 12): a model made after such a photograph would have to carry its licence.
     * -ND, -NC, "all rights reserved", an unknown or an empty name never did.
     */
    public static function free(string $licence): bool
    {
        $l = trim($licence);
        if ($l === '' || preg_match('/\bND\b|no ?deriv|\bNC\b|non-?commercial|\bSA\b|share-?\s?alike|GFDL|\bGNU\b|free art|\bFAL\b|copyleft|all rights reserved|fair use|copyrighted(?! free)/i', $l)) {
            return false;
        }

        return (bool) preg_match('/^(CC0|CC[- ]?zero|CC[- ]BY\b|public domain|PD\b|PDM\b|no restrictions|attribution\b|copyrighted free use)/i', $l);
    }

    /** A landmark with what its library record knows better: the true height of its top (`top_m` in meta.json, put in by hand). */
    private static function known(array $l): array
    {
        $meta = is_file($p = self::root().'/'.$l['id'].'/meta.json') ? json_decode((string) file_get_contents($p), true) : null;
        if (is_numeric($meta['top_m'] ?? null) && (float) $meta['top_m'] > 0) {
            $l['top_m'] = (float) $meta['top_m'];
        }

        return $l;
    }

    /** The credit of the photograph a library model was made after (meta.json), or null. */
    public static function creditOf(string $qid): ?array
    {
        $meta = is_file($p = self::root().'/'.$qid.'/meta.json') ? json_decode((string) file_get_contents($p), true) : null;

        return is_array($meta['credit'] ?? null) ? $meta['credit'] : null;
    }

    /**
     * Fills in the credit of every library model that names its photograph and has none yet (models made before the
     * credit was stored). Nothing is generated.
     *
     * @return list<array{id: string, photo: string, credit: ?array<string, mixed>}>
     */
    public function backfillCredits(): array
    {
        $rows = [];
        foreach (File::directories(self::root()) as $dir) {
            $meta = is_file($dir.'/meta.json') ? json_decode((string) file_get_contents($dir.'/meta.json'), true) : null;
            if (! is_array($meta) || empty($meta['photo']) || ! empty($meta['credit'])) {
                continue;
            }
            $credit = $this->credits([(string) $meta['photo']])[(string) $meta['photo']] ?? null;
            if ($credit) {
                File::put($dir.'/meta.json', (string) json_encode($meta + ['credit' => $credit], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            }
            $rows[] = ['id' => basename($dir), 'photo' => (string) $meta['photo'], 'credit' => $credit];
        }

        return $rows;
    }
}
