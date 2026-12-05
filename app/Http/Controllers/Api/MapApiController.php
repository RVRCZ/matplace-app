<?php

namespace App\Http\Controllers\Api;

use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapCuzk;
use App\Domain\Tools\MapData;
use App\Domain\Tools\MapDataUnavailable;
use App\Engines\Exceptions\EngineException;
use App\Http\Controllers\Controller;
use App\Models\ModelFile;
use App\Support\MeshResponse;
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
    public function places(Request $request, MapData $data, MapCuzk $cuzk): JsonResponse
    {
        $q = (string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:120']])['q'];
        // a Czech address with a house number ("Akátová 435 Štěnovice") is looked up in the register of addresses first:
        // its point is the house itself, where the geocoder often knows the street only
        $addresses = config('maps.measured.enabled', true) ? $cuzk->addresses($q) : [];
        try {
            return response()->json(['places' => array_slice(array_merge($addresses, $data->places($q, app()->getLocale())), 0, 8)]);
        } catch (MapDataUnavailable $e) {
            if ($addresses) {
                return response()->json(['places' => $addresses]);
            }

            return response()->json(['error' => $e->reason, 'message' => __('map.error.'.$e->reason)], 503);
        }
    }

    /** POST /api/tools/map/preview {params} → PNG of the area from above (600 × 600) + X-Map-Meta {buildings, roads_m, scale} */
    public function preview(Request $request, MapBuilder $maps, MapCuzk $cuzk): BinaryFileResponse|JsonResponse
    {
        if (! $maps->available()) {
            return response()->json(['error' => 'tool_unavailable'], 503);
        }
        $clean = MapBuilder::clean((array) $request->validate(MapBuilder::rules())['params']);
        if ($clean['type'] === MapBuilder::PLACE) {
            // a place from measurements: the survey's aerial photograph of the very window (a click on it moves the centre);
            // outside Czechia, or when the survey does not answer, the picture of the city OpenStreetMap would make
            if (MapBuilder::measured($clean)) {
                try {
                    $jpg = $cuzk->aerial((float) $clean['lat'], (float) $clean['lon'], (int) $clean['side']);
                    $mm = (int) $clean['size'] - (trim((string) $clean['name']) !== '' ? 12 : 0);

                    return response()->file($jpg, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store',
                        'X-Map-Meta' => (string) json_encode(['method' => 'measured', 'scale' => '1 : '.number_format(round((int) $clean['side'] * 1000 / $mm, -1), 0, '', ' ')])]);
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
        $user = $request->user();
        // a public service behind every map: a few a day for a visitor, more for an account, no limit for the admin
        $key = 'map:'.($user ? 'u'.$user->id : 'ip'.$request->ip());
        $most = $user ? MapBuilder::DAILY['user'] : MapBuilder::DAILY['anon'];
        if (! $user?->isAdmin() && RateLimiter::tooManyAttempts($key, $most)) {
            $hours = max(1, (int) ceil(RateLimiter::availableIn($key) / 3600));

            return response()->json(['error' => 'daily_limit', 'retry_in' => RateLimiter::availableIn($key), 'message' => __('map.error.daily_limit', ['n' => $most, 'h' => $hours])], 429);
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
