<?php

namespace App\Http\Controllers\Api;

use App\Domain\Farm\FarmGate;
use App\Domain\Farm\FarmRefusal;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapData;
use App\Domain\Tools\MapDataUnavailable;
use App\Domain\Tools\MapProviders;
use App\Domain\Tools\MapVillage;
use App\Engines\Exceptions\EngineException;
use App\Http\Controllers\Controller;
use App\Models\AnonymousSession;
use App\Models\ModelFile;
use App\Support\MeshResponse;
use App\Support\Track;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The 3D map of a city or a landscape (/tools/map): places, the picture of the area, the design made in the queue. */
class MapApiController extends Controller
{
    /** POST /api/tools/map/places {q} → {places: [{name, kind, country, display, lat, lon}]} the places a name may mean */
    public function places(Request $request, MapData $data, MapProviders $providers): JsonResponse
    {
        $q = (string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:120']])['q'];
        // a Czech address with a house number ("Akátová 435 Štěnovice") is looked up in the register of addresses first:
        // its point is the house itself, where the geocoder often knows the street only
        $addresses = config('maps.measured.enabled', true) ? $providers->addresses($q) : [];
        try {
            // (answers kept from before the kinds were put into the page's words are put into them here)
            $found = array_map(fn (array $p) => ['kind' => MapData::kindOf((string) ($p['kind'] ?? ''))] + $p, $data->places($q, app()->getLocale()));

            return response()->json(['places' => array_slice(array_merge($addresses, $found), 0, 8)]);
        } catch (MapDataUnavailable $e) {
            if ($addresses) {
                return response()->json(['places' => $addresses]);
            }

            return response()->json(['error' => $e->reason, 'message' => __('map.error.'.$e->reason)], 503);
        }
    }

    /** POST /api/tools/map/preview {params} → PNG of the area from above (600 × 600) + X-Map-Meta {buildings, roads_m, scale} */
    public function preview(Request $request, MapBuilder $maps, MapProviders $providers): BinaryFileResponse|JsonResponse
    {
        if (! $maps->available()) {
            return response()->json(['error' => 'tool_unavailable'], 503);
        }
        $clean = MapBuilder::clean((array) $request->validate(MapBuilder::rules())['params']);
        abort_if(MapVillage::isComposition($clean) && ! MapVillage::offered(), 404);      // maps of tiles are switched off (config maps.compositions)
        if (MapVillage::isComposition($clean)) {
            // a composition of tiles: the aerial photograph of the whole area with the tiles drawn and named
            if (! MapBuilder::measured($clean)) {
                return response()->json(['error' => 'no_village', 'message' => __('map.error.no_village')], 422);
            }
            try {
                $village = app(MapVillage::class);
                $plan = $village->plan($clean);

                return response()->file($village->picture($plan), ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store',
                    'X-Map-Meta' => (string) json_encode(['method' => 'measured', 'scale' => $plan['scale'], 'tiles' => count($plan['tiles']), 'cols' => $plan['cols'], 'rows' => $plan['rows'],
                        'assembled' => $plan['assembled'], 'village' => rawurlencode($plan['name'])])]);
            } catch (MapDataUnavailable $e) {
                return response()->json(['error' => $e->reason, 'message' => __('map.error.'.$e->reason, ['max' => MapVillage::MAX_TILES])], in_array($e->reason, ['no_village', 'too_many_tiles'], true) ? 422 : 503);
            }
        }
        if ($clean['type'] === MapBuilder::PLACE) {
            // a place from measurements: the survey's aerial photograph of the very window (a click on it moves the centre);
            // outside Czechia, or when the survey does not answer, the picture of the city OpenStreetMap would make
            if (MapBuilder::measured($clean)) {
                try {
                    $jpg = $providers->for((float) $clean['lat'], (float) $clean['lon'])->aerial((float) $clean['lat'], (float) $clean['lon'], (int) $clean['side']);
                    $mm = (int) $clean['size'] - (trim((string) $clean['name']) !== '' ? MapBuilder::STRIP : 0);

                    return response()->file($jpg, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store',
                        'X-Map-Meta' => (string) json_encode(['method' => 'measured', 'scale' => MapBuilder::scaleOf((int) $clean['side'], $mm)])]);
                } catch (MapDataUnavailable) {
                    // the old way below
                }
            }
            $clean = MapBuilder::asCity($clean);
            $osm = true;
        }
        $png = storage_path('app/tmp/map/'.Str::uuid().'.png');
        try {
            $meta = $maps->preview($maps->sources($clean), $png) + (isset($osm) ? ['method' => 'osm'] : []);
        } catch (MapDataUnavailable $e) {
            return response()->json(['error' => $e->reason, 'message' => __('map.error.'.$e->reason)], 503);
        } catch (EngineException $e) {
            @unlink($png);

            return response()->json(['error' => 'map_failed', 'message' => self::explain($e->getMessage())], 422);
        }

        return response()->file($png, ['Content-Type' => 'image/png', 'X-Map-Meta' => (string) json_encode($meta), 'Cache-Control' => 'no-store'])->deleteFileAfterSend(true);
    }

    /** POST /api/tools/map {params} → a model file made in the queue (ask /api/files/{uuid}; `map.stage` says the phase) */
    public function create(Request $request, MapBuilder $maps): JsonResponse
    {
        if (! $maps->available()) {
            return response()->json(['error' => 'tool_unavailable'], 503);
        }
        $params = (array) $request->validate(MapBuilder::rules())['params'];
        // maps of tiles are switched off (config maps.compositions): refused, never built as something else
        abort_if(MapVillage::isComposition(MapBuilder::clean($params)) && ! MapVillage::offered(), 404);
        $user = $request->user();
        // a public service behind every map: a few a day for a visitor, more for an account, no limit for the admin
        $key = 'map:'.($user ? 'u'.$user->id : 'ip'.$request->ip());
        $most = $user ? MapBuilder::DAILY['user'] : MapBuilder::DAILY['anon'];
        if (! $user?->isAdmin() && RateLimiter::tooManyAttempts($key, $most)) {
            $hours = max(1, (int) ceil(RateLimiter::availableIn($key) / 3600));

            return response()->json(['error' => 'daily_limit', 'retry_in' => RateLimiter::availableIn($key), 'message' => MapBuilder::many('map.error.daily_limit', (int) $most, ['h' => $hours])], 429);
        }
        $file = $maps->create($params, $request->attributes->get('anon_session'), $user);
        $user?->isAdmin() || RateLimiter::hit($key, 86400);
        File::ensureDirectoryExists(storage_path('app/tmp/map'));

        return response()->json(['file' => UploadController::describe($file)], 201);
    }

    /**
     * GET /api/tools/map/{uuid}/design.stl → the one-colour solid of a place from measurements as it was written: its
     * triangles sorted by what they show (`map.groups` of the file's description says the runs), so the page paints
     * the very solid that is printed. 404 for any other file.
     */
    public function design(Request $request, ModelFile $modelFile): BinaryFileResponse
    {
        $path = $this->measured($modelFile);

        return MeshResponse::make($request, $path);
    }

    /** GET /api/tools/map/{uuid}/design.3mf → the five colour parts as a project for a printer with several filaments. */
    public function project(ModelFile $modelFile): BinaryFileResponse
    {
        $path = $this->measured($modelFile).'.design.3mf';
        abort_unless(is_file($path), 404);

        return response()->download($path, preg_replace('/\.stl$/', '', $modelFile->original_name).'-colours.3mf', ['Content-Type' => 'model/3mf']);
    }

    /**
     * POST /api/tools/map/{uuid}/tiles/quote {material?} → {quote: {count, total, currency, minutes, grams, days, boxes, tiles}}
     * what the composition costs as the one order it is (the farm's price before the slice); quote null when the
     * farm cannot name it.
     */
    public function tilesQuote(Request $request, ModelFile $modelFile, MapVillage $village): JsonResponse
    {
        abort_unless(MapVillage::offered(), 404);
        $this->measured($modelFile);
        abort_unless(MapVillage::tilesOf($modelFile), 404);
        $material = $request->validate(['material' => ['nullable', 'string', 'max:40']])['material'] ?? null;

        return response()->json(['quote' => $village->quote($modelFile, $request->user(), $this->session($request), $material)]);
    }

    /**
     * POST /api/tools/map/{uuid}/tiles/order {material?} → 201 {order: {url, number, tiles}, quote}: ONE order for the whole
     * composition, its tiles the parts (as a giant statue's, docs/W.md section 12). Nothing is paid here: the order waits
     * for its colour and its payment.
     */
    public function tilesOrder(Request $request, ModelFile $modelFile, MapVillage $village): JsonResponse
    {
        abort_unless(MapVillage::offered(), 404);
        $this->measured($modelFile);
        $tiles = MapVillage::tilesOf($modelFile);
        abort_unless($tiles, 404);
        $material = $request->validate(['material' => ['nullable', 'string', 'max:40']])['material'] ?? null;
        if (! FarmGate::open($request->user())) {
            return response()->json(['error' => 'closed', 'message' => __('farm.refuse.closed')], 403);
        }
        try {
            $order = $village->order($modelFile, $request->user(), $request->user() ? null : $this->session($request), $material);
        } catch (FarmRefusal $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->text()], 422);
        }
        Track::event('map_tiles', $modelFile, ['tiles' => count($tiles)]);

        return response()->json(['quote' => $village->quote($modelFile, $request->user(), $this->session($request), $material),
            'order' => ['url' => route('farm.orders.show', $order), 'tiles' => count($tiles), 'note' => (string) $order->note]], 201);
    }

    private function session(Request $request): ?AnonymousSession
    {
        $session = $request->attributes->get('anon_session');

        return $session instanceof AnonymousSession && $session->exists ? $session : null;
    }

    /** The file of a place from measurements on disk, or 404. */
    private function measured(ModelFile $f): string
    {
        $path = Storage::disk(ModelFile::DISK)->path($f->storage_path);
        abort_unless($f->origin === 'tool' && $f->kind() === MapBuilder::KIND && ($f->tool_params['notes']['method'] ?? '') === 'measured' && $f->isReady() && is_file($path), 404);

        return $path;
    }

    /** The builder's code in the visitor's words; an unknown one gets the general line. */
    public static function explain(string $code): string
    {
        $key = 'map.error.'.preg_replace('/:.*$/', '', $code);

        return __($key) === $key ? __('map.error.map_failed') : __($key);
    }
}
