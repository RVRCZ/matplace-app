<?php

namespace App\Jobs;

use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapDataUnavailable;
use App\Domain\Tools\MapUnfinished;
use App\Domain\Tools\MapVillage;
use App\Engines\Exceptions\EngineException;
use App\Models\ModelFile;
use App\Support\Stopwatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Makes the map of a design (/tools/map): fetches the data of the place (or takes them from the cache), builds the
 * STL with engines/python/map_tool.py, keeps what the print and the viewer need in tool_params (the colours by
 * height, the notes), and hands the file to the usual processing (ProcessModelFile) that makes it ready. The phase
 * goes to <original.stl>.stage for the page: osm → terrain → reading → buildings → roads → writing → done.
 *
 * A place from measurements (type "place", docs/W.md section 10) is tried with the Czech survey's data first
 * (heights → photo → outlines → monument → reading → roofs → … → done); outside Czechia, or when the survey or the
 * builder fails, the same window is built as a city from OpenStreetMap, and notes.method says which one it was.
 */
class BuildMap implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * A single map is built in under a minute; a composition of 16 tiles on 250 to 350 mm plates takes ten to fifteen
     * minutes with its downloads (measured: docs/W.md section 13). The limit is the one the farm's own preparation
     * already has on the same queue (PrepareFarmOrder: 1 500 s), so no worker needs a longer leash than it has.
     */
    public int $timeout = 1500;

    public function __construct(public readonly int $modelFileId)
    {
        $this->onQueue(config('queue.interactive'));
    }

    public function handle(MapBuilder $maps): void
    {
        $file = ModelFile::find($this->modelFileId);
        if (! $file || $file->status !== ModelFile::STATUS_UPLOADED || $file->kind() !== MapBuilder::KIND) {
            return;
        }
        $params = (array) $file->tool_params;
        $clock = (new Stopwatch)->note('started', round(microtime(true), 1))->since('queue', $file->created_at?->getTimestamp());
        $dst = Storage::disk(ModelFile::DISK)->path($file->storage_path);
        $stage = function (string $name) use ($dst): void {
            File::ensureDirectoryExists(dirname($dst));
            @file_put_contents($dst.'.stage', $name);
        };
        try {
            $file->status = ModelFile::STATUS_PROCESSING;
            $file->save();
            $built = null;
            $fallback = null;
            if (($params['type'] ?? '') === MapBuilder::PLACE) {
                if (MapVillage::isComposition($params)) {
                    // a composition of tiles is measurements or nothing: no other data would make its tiles meet
                    if (! MapBuilder::measured($params)) {
                        throw new MapDataUnavailable('no_village', 'a composition outside the survey');
                    }
                    $built = $clock->measure('build', fn () => app(MapVillage::class)->build($file, $dst, $stage, array_filter(['subject_type' => 'model_file', 'subject_id' => $file->id, 'user_id' => $file->owner_user_id, 'session_id' => $file->anonymous_session_id]), (int) config('maps.chunk_seconds', 420)));
                } elseif (MapBuilder::measured($params)) {
                    try {
                        $sources = $clock->measure('fetch', fn () => $maps->measuredSources($params, $stage, array_filter(['subject_type' => 'model_file', 'subject_id' => $file->id, 'user_id' => $file->owner_user_id, 'session_id' => $file->anonymous_session_id])));
                        $built = $clock->measure('build', fn () => $maps->buildMeasured($sources, $dst, 540));
                        $built['notes']['monuments_made'] = array_values((array) ($sources['monument_report'] ?? []));
                    } catch (MapDataUnavailable|EngineException $e) {
                        // the survey is down, or the window has no measurements: the map is made the old way, and says so
                        Log::warning('BuildMap: the measured method failed, OpenStreetMap is used', ['id' => $file->id, 'error' => $e->getMessage()]);
                        $fallback = $e instanceof MapDataUnavailable ? $e->reason : mb_substr($e->getMessage(), 0, 60);
                        @unlink($dst);
                    }
                } else {
                    $fallback = 'outside';
                }
            }
            if ($built === null) {
                $osm = MapBuilder::asCity($params);
                $sources = $clock->measure('fetch', fn () => $maps->sources($osm, $stage));
                $built = $clock->measure('build', fn () => $maps->build($sources, $dst, 540));
                $built['notes']['method'] = 'osm';
                if ($fallback !== null) {
                    $built['notes']['fallback'] = $fallback;
                }
            }
            @unlink($dst.'.stage');
            $notes = $built['notes'];
            $params['notes'] = array_diff_key($notes, ['regions' => 1, 'color_changes' => 1, 'colors' => 1]);
            $params['regions'] = array_values((array) ($notes['regions'] ?? []));
            // the colours by height: what the farm ticks its spools by and the slicer project stops the printer for
            $params['color_changes'] = array_values((array) ($notes['color_changes'] ?? []));
            $params['multi_material'] = false;
            // a composition of tiles: its tiles as the parts the one order prints (MapVillage::build)
            foreach ((array) ($built['params'] ?? []) as $key => $value) {
                $params[$key] = $value;
            }
            $file->tool_params = $params;
            $file->size_bytes = filesize($dst);
            $file->sha256 = hash_file('sha256', $dst);
            $file->status = ModelFile::STATUS_UPLOADED;
            $file->save();
            ProcessModelFile::dispatchSync($file->id);
            $file->refresh();
            $file->timings = $clock->merge((array) ($file->timings ?? []))->note('finished', round(microtime(true), 1))->toArray();
            $file->save();
        } catch (MapUnfinished $e) {
            // a composition of many tiles goes on in a new job at the end of the queue, so nobody else's map waits for all of it
            $file->status = ModelFile::STATUS_UPLOADED;
            $file->save();
            self::dispatch($file->id);
        } catch (\Throwable $e) {
            Log::warning('BuildMap failed', ['id' => $file->id, 'error' => $e->getMessage()]);
            @unlink($dst.'.stage');
            $file->status = ModelFile::STATUS_FAILED;
            // the code the page translates: a service that did not answer, or what the builder said
            $file->error = $e instanceof MapDataUnavailable ? $e->reason : mb_substr($e->getMessage(), 0, 200);
            // the detail (which server said what) stays with the file: the log line is gone sooner than the question why
            $file->timings = $clock->note('failed', true)->note('failed_why', mb_substr($e->getMessage(), 0, 300))->note('finished', round(microtime(true), 1))->toArray();
            $file->save();
        }
    }
}
