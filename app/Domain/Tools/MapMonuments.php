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

    public function __construct(private readonly PythonTool $python) {}

    public static function root(): string
    {
        return MapData::root().'/monuments';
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
        File::put($dir.'/meta.json', (string) json_encode($meta + ['id' => $qid, 'kept_at' => now()->toIso8601String()], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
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
    public function forWindow(float $lat, float $lon, int $sideM, ?callable $stage = null, array $context = []): array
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
            if ($stl = self::modelOf($l['id'])) {
                $models[] = $l + ['stl' => $stl];
                $report[] = ['id' => $l['id'], 'name' => $l['name'], 'from' => 'library'];
            } else {
                $missing[] = $l;
            }
        }
        $most = max(0, (int) config('maps.monuments.per_map', 2));
        if ($missing && $most > 0) {
            foreach ($this->make($this->notable($missing), $most, $stage, $context) as $made) {
                $report[] = array_diff_key($made, ['landmark' => 1, 'stl' => 1]);
                if (! empty($made['stl'])) {
                    $models[] = $made['landmark'] + ['stl' => $made['stl']];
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
     * The landmarks that have a photograph, the most notable first (the number of Wikipedia articles about the item,
     * a building before a point when they are level): one Wikidata request for all of them, kept 30 days.
     *
     * @param  list<array<string, mixed>>  $landmarks
     * @return list<array<string, mixed>> each with `photo` (the Commons file name) and `links`
     */
    public function notable(array $landmarks): array
    {
        $ids = array_slice(array_column($landmarks, 'id'), 0, 50);
        if (! $ids) {
            return [];
        }
        $facts = Cache::remember('map:wikidata:'.md5(implode('|', $ids)), now()->addDays(MapData::KEEP_DAYS), function () use ($ids) {
            $res = Http::timeout(40)->retry(2, 800, throw: false)->withHeaders(['User-Agent' => MapData::USER_AGENT])
                ->get(self::WIKIDATA, ['action' => 'wbgetentities', 'ids' => implode('|', $ids), 'props' => 'claims|sitelinks', 'format' => 'json']);
            $out = [];
            foreach ((array) ($res->ok() ? $res->json('entities') : []) as $qid => $entity) {
                $photo = $entity['claims']['P18'][0]['mainsnak']['datavalue']['value'] ?? null;
                $out[$qid] = ['photo' => is_string($photo) ? $photo : null, 'links' => count((array) ($entity['sitelinks'] ?? []))];
            }

            return $out;
        });
        $with = [];
        foreach ($landmarks as $l) {
            $f = $facts[$l['id']] ?? null;
            if ($f && $f['photo']) {
                $with[] = $l + ['photo' => $f['photo'], 'links' => (int) $f['links']];
            }
        }
        usort($with, fn ($a, $b) => [$b['links'], $b['kind'] === 'building' ? 1 : 0, $b['size_m']] <=> [$a['links'], $a['kind'] === 'building' ? 1 : 0, $a['size_m']]);

        return $with;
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
                    $out[] = $stl ? ['id' => $l['id'], 'name' => $l['name'], 'from' => 'generated', 'stl' => self::keep($l['id'], $stl, self::meta($l)), 'landmark' => $l]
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
                $running[] = ['l' => $l, 'dir' => $dir, 'task' => (string) $pending['task'], 'lock' => $lock];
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
                    $out[] = ['id' => $r['l']['id'], 'name' => $r['l']['name'], 'from' => 'generated', 'stl' => self::keep($r['l']['id'], $stl, self::meta($r['l']) + ['task' => $r['task'], 'credits' => 40]), 'landmark' => $r['l']];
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

    private static function meta(array $l): array
    {
        return array_intersect_key($l, array_flip(['name', 'kind', 'what', 'photo', 'links', 'lat', 'lon'])) + ['source' => 'Wikimedia Commons photograph → Gemini picture → Tripo model'];
    }
}
