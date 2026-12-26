<?php

namespace App\Http\Controllers\Api;

use App\Domain\Files\PaintedColors;
use App\Domain\Generation\BustStyles;
use App\Domain\Generation\PedestalChanger;
use App\Domain\Tools\MapColours;
use App\Domain\Tools\ModelPainter;
use App\Domain\Tools\ModelRepair;
use App\Domain\Tools\MoldGenerator;
use App\Engines\Contracts\ProjectExporter;
use App\Engines\DTO\SliceParams;
use App\Engines\Exceptions\EngineException;
use App\Engines\Mesh\PreviewMesh;
use App\Engines\Project\ColorChange;
use App\Http\Controllers\Controller;
use App\Models\ModelFile;
use App\Support\MeshResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ModelFileController extends Controller
{
    /** GET /api/printers — printers a ready-made slicer project can be made for, grouped for a two-step picker */
    public function printers(ProjectExporter $exporter): JsonResponse
    {
        $groups = [];
        foreach ($exporter->printers() as $p) {
            $slicer = $p['slicer'] ?? 'orca';
            // Prusa owners choose by the program they use; every other brand has one entry
            $label = $p['vendor_label'] === 'Prusa' ? 'Prusa ('.($slicer === 'prusaslicer' ? 'PrusaSlicer' : 'OrcaSlicer').')' : $p['vendor_label'];
            $groups[$label][] = ['id' => $p['id'], 'model' => $p['model'], 'slicer' => $slicer, 'bed' => $p['bed'], 'materials' => $p['materials']];
        }
        ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);

        return response()->json(['vendors' => array_map(fn ($v, $list) => ['vendor' => $v, 'printers' => $list], array_keys($groups), $groups)])
            ->header('Cache-Control', 'public, max-age=3600');
    }

    /** GET /api/files/{uuid}/project.3mf?printer=…&material=…&quality=…&infill=…&supports=…&scale=… */
    public function project(Request $request, ModelFile $modelFile, ProjectExporter $exporter, PaintedColors $painted): BinaryFileResponse|JsonResponse
    {
        abort_unless($modelFile->isReady(), 404);
        $data = $request->validate([
            'printer' => ['required', 'string', 'max:80'],
            'material' => ['nullable', 'string', 'max:10'],
            'quality' => ['nullable', 'in:draft,standard,fine'],
            'infill' => ['nullable', 'integer', 'min:0', 'max:100'],
            'supports' => ['nullable'],
            'scale' => ['nullable', 'numeric', 'min:0.1', 'max:10'],
        ]);
        $hints = $modelFile->printHints();
        // "auto" supports become the tool's recommendation: a project file has to say yes or no
        $supports = $data['supports'] ?? 'auto';
        $data['supports'] = in_array($supports, ['auto', '', null], true) ? (int) ($hints['supports'] ?? false) : (int) (bool) $supports;
        $params = SliceParams::fromArray(['tree' => $modelFile->wantsTreeSupports(), 'vase' => (bool) ($hints['vase'] ?? false)] + $data);
        // a painted file, and a statue or a map with its coloured twin, open in their colours (the STL beside is the one-colour way)
        $source = self::inColours($modelFile);
        $work = sys_get_temp_dir().'/mp_painted_'.Str::random(12).'.3mf';
        try {
            $colours = $source ? $painted->forProject($source, $work, (float) $params->scale) : null;
            $stl = $source?->absoluteStlPath();
            if (! $colours) {
                try {
                    // a plate with its colours flush, the inlays of /tools/colors: a filament per part
                    $colours = PaintedColors::ofDesign($modelFile);
                    $stl = $colours['stl'] ?? null;
                } catch (\Throwable $e) {
                    Log::warning('The parts of a design could not be made, exported in one colour', ['file' => $modelFile->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                }
            }
            $hints = ['kind' => $modelFile->kind()];
            $path = null;
            if ($colours) {
                try {
                    $path = $exporter->export($stl, $data['printer'], $params, $hints + ['colours' => $colours]);
                } catch (EngineException $e) {
                    // a printer whose presets do not take several filaments: better the model in one colour than none
                    Log::warning('Project in colours failed, exported in one colour', ['file' => ($source ?? $modelFile)->id, 'printer' => $data['printer'], 'error' => mb_substr($e->getMessage(), 0, 300)]);
                }
            }
            $path ??= $exporter->export($modelFile->absoluteStlPath(), $data['printer'], $params, $hints);
            // a plate with a code or a text on it: the project stops the printer for the second colour above the plate
            // (a picture in colours stops once for every colour that lies higher)
            if ($changes = $modelFile->colorChanges((float) $params->scale)) {
                ColorChange::addAll($path, $changes);
            }
        } catch (EngineException $e) {
            return response()->json(['error' => 'export_failed', 'message' => $e->getMessage()], 422);
        } finally {
            @unlink($work);
        }
        $name = Str::slug(pathinfo($modelFile->original_name, PATHINFO_FILENAME)) ?: 'model';

        return response()->download($path, $name.'-'.$data['printer'].'.3mf', ['Content-Type' => 'model/3mf'])->deleteFileAfterSend(true);
    }

    /** The file that holds the colours of this one: itself when painted, else its coloured twin (ModelPainter, MapColours). */
    private static function inColours(ModelFile $file): ?ModelFile
    {
        foreach ([$file, ModelPainter::twinOf($file), MapColours::twinOf($file)] as $f) {
            if ($f && $f->isReady() && PaintedColors::painted($f) && is_file((string) $f->absoluteStlPath())) {
                return $f;
            }
        }

        return null;
    }

    /**
     * POST /api/files/{uuid}/print-colour {color} — the figure of a generated statuette in another filament colour (the
     * colour dots under its preview): the model's painted twin is made anew with that colour and the model goes to
     * print with it. `color` is one of the colours the page offered (ModelPainter::figureColours). → {print_uuid, print_look}
     */
    public function printColour(Request $request, ModelFile $modelFile, ModelPainter $painter): JsonResponse
    {
        abort_unless($modelFile->isReady() && $modelFile->origin === 'generated' && ($look = ModelPainter::lookOf($modelFile)) !== null, 404);
        $data = $request->validate(['color' => ['required', 'integer']]);
        $colour = collect(ModelPainter::figureColours($look['base']))->firstWhere('id', (int) $data['color']);
        if (! $colour || ! ($twin = $painter->recolour($modelFile, $colour['hex']))) {
            return response()->json(['error' => 'colour_unavailable', 'message' => __('look.print.unavailable')], 422);
        }

        return response()->json(['print_uuid' => $twin->uuid, 'print_look' => ModelPainter::lookOf($modelFile->refresh())]);
    }

    /** POST /api/files/{uuid}/pedestal — another base, name or front for a generated bust or figure; answers with the new file */
    public function pedestal(Request $request, ModelFile $modelFile, PedestalChanger $changer): JsonResponse
    {
        $pet = $changer->petState($modelFile) !== null;
        abort_unless($modelFile->isReady() && ($pet || $changer->state($modelFile) !== null), 404);
        // a bust style the owner has hidden (BustStyles, /admin/ai) cannot be chosen anew; the one this model already
        // has stays allowed, so its name or its front can still be changed
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', $pet ? PedestalChanger::PET_TYPES : app(BustStyles::class)->allowed($changer->state($modelFile)['type'] ?? null))],
            'name' => ['nullable', 'string', 'max:24'],
            'dedication' => ['nullable', 'string', 'max:40'],
            'name_side' => ['nullable', 'in:'.implode(',', PedestalChanger::PET_NAME_SIDES)],
            'front' => ['nullable', 'in:'.implode(',', PedestalChanger::FRONTS)],
            'sink' => ['nullable', 'integer', 'in:'.implode(',', PedestalChanger::SINKS)],
            'tidy' => ['nullable', 'boolean'],
            // the height of the base in mm; nothing = the automatic one (PedestalChanger::heightRange)
            'pedestal_h' => ['nullable', 'numeric', 'min:0', 'max:'.PedestalChanger::HEIGHT_MAX],
            // a bust only: where the chest is cut and how far it leans, both from the whole figure kept beside the file
            'cut_shift' => ['nullable', 'integer', 'in:'.implode(',', PedestalChanger::CUT_SHIFTS)],
            'pitch' => ['nullable', 'integer', 'in:'.implode(',', PedestalChanger::PITCHES)],
        ]);
        if (! $pet && (! empty($data['cut_shift']) || ! empty($data['pitch'])) && ! ($changer->state($modelFile)['cut_controls'] ?? false)) {
            return response()->json(['error' => 'cut_unavailable'], 422);
        }
        try {
            $new = $pet ? $changer->changePet($modelFile, $data) : $changer->change($modelFile, $data, $data['front'] ?? 'keep', (int) ($data['sink'] ?? 0), (bool) ($data['tidy'] ?? true), (int) ($data['cut_shift'] ?? 0), (int) ($data['pitch'] ?? 0));
        } catch (\RuntimeException) {
            return response()->json(['error' => 'pedestal_failed'], 422);
        }

        return response()->json(['file' => UploadController::describe($new)], 201);
    }

    /** POST /api/files/{uuid}/mold {type?, wall?, axis?, split?} — casting mold around this model (printed two-part, or for silicone); answers with the new file */
    public function mold(Request $request, ModelFile $modelFile, MoldGenerator $molds): JsonResponse
    {
        abort_unless($modelFile->isReady() && $modelFile->kind() !== 'mold', 404);
        if (! $molds->available()) {
            return response()->json(['error' => 'mold_unavailable'], 503);
        }
        $data = $request->validate([
            'type' => ['nullable', 'in:'.implode(',', MoldGenerator::TYPES)],
            'parts' => ['nullable', 'integer', 'in:'.implode(',', MoldGenerator::PARTS)],
            'fill' => ['nullable', 'boolean'],
            'wall' => ['nullable', 'integer', 'in:'.implode(',', MoldGenerator::WALLS)],
            'axis' => ['nullable', 'in:'.implode(',', MoldGenerator::AXES)],
            'split' => ['nullable', 'integer', 'in:'.implode(',', MoldGenerator::SPLITS)],
            'variant' => ['nullable', 'in:'.implode(',', MoldGenerator::VARIANTS)],
            'vents' => ['nullable', 'in:'.implode(',', MoldGenerator::VENTS)],
            'core' => ['nullable', 'boolean'],
            'core_wall' => ['nullable', 'integer', 'in:'.implode(',', MoldGenerator::CORE_WALLS)],
            'keys_type' => ['nullable', 'in:'.implode(',', MoldGenerator::KEY_TYPES)],
            'funnel_at' => ['nullable', 'in:'.implode(',', MoldGenerator::FUNNELS)],
            'clearance' => ['nullable', 'in:'.implode(',', MoldGenerator::CLEARANCES)],
        ]);
        try {
            $new = $molds->make($modelFile, $data);
        } catch (EngineException $e) {
            return response()->json(['error' => 'mold_failed', 'reason' => $e->getMessage()], $e->getMessage() === 'mold_unavailable' ? 503 : 422);
        }

        return response()->json(['file' => UploadController::describe($new)], 201);
    }

    /** POST /api/files/{uuid}/mold/analysis {parts?, axis?, split?} — what a printed mold would hold on to, and which triangles */
    public function moldAnalysis(Request $request, ModelFile $modelFile, MoldGenerator $molds): JsonResponse
    {
        abort_unless($modelFile->isReady() && $modelFile->kind() !== 'mold', 404);
        $data = $request->validate([
            'parts' => ['nullable', 'integer', 'in:'.implode(',', MoldGenerator::PARTS)],
            'axis' => ['nullable', 'in:'.implode(',', MoldGenerator::AXES)],
            'split' => ['nullable', 'integer', 'in:'.implode(',', MoldGenerator::SPLITS)],
        ]);
        try {
            return response()->json(['analysis' => $molds->analyse($modelFile, $data)]);
        } catch (EngineException $e) {
            return response()->json(['error' => 'mold_failed', 'reason' => $e->getMessage()], $e->getMessage() === 'mold_unavailable' ? 503 : 422);
        }
    }

    /** GET /api/files/{uuid}/mold/cast.stl | cast.bin — the casting of a mold with filled undercuts, and its added triangles */
    public function moldCast(ModelFile $modelFile, string $name): BinaryFileResponse
    {
        $path = MoldGenerator::castPath($modelFile, $name);
        abort_unless($modelFile->isReady() && $path, 404);

        return response()->file($path, ['Content-Type' => $name === 'cast.stl' ? 'model/stl' : 'application/octet-stream', 'Cache-Control' => 'private, max-age=3600']);
    }

    /** POST /api/files/{uuid}/repair → a new model file of kind "repaired" with the report of what was done. */
    public function repair(ModelFile $modelFile, ModelRepair $repairs): JsonResponse
    {
        abort_unless($modelFile->isReady(), 404);
        if (! $repairs->available()) {
            return response()->json(['error' => 'repair_unavailable'], 503);
        }
        try {
            $new = $repairs->make($modelFile);
        } catch (EngineException $e) {
            return response()->json(['error' => 'repair_failed', 'reason' => $e->getMessage()], $e->getMessage() === 'repair_unavailable' ? 503 : 422);
        }

        return response()->json(['file' => UploadController::describe($new)], 201);
    }

    /**
     * GET /api/files/{uuid}/pieces.stl → a painted file's model with X-Pieces: [{name: color_n, tris: [from, to)}], so the
     * order page shows it in the colours chosen before its parts are made (PaintedColors::pieces). 404 for any other file.
     */
    public function pieces(Request $request, ModelFile $modelFile, PreviewMesh $previews): BinaryFileResponse
    {
        $pieces = $modelFile->isReady() ? PaintedColors::pieces($modelFile) : null;
        abort_unless($pieces && is_file((string) $modelFile->absoluteStlPath()), 404);
        // a big one in its light copy, the same pieces by the copy's own triangles
        if ($light = $previews->ofFile($modelFile)) {
            $pieces = array_map(fn ($p, $g) => ['name' => $p['name'], 'tris' => [$g['from'], $g['to']]], $pieces, (array) $light['groups']);
        }

        return MeshResponse::make($request, $light['path'] ?? (string) $modelFile->absoluteStlPath(), ['X-Pieces' => (string) json_encode($pieces)]);
    }

    /**
     * GET /api/files/{uuid}/view.stl — the model for the viewer alone: a light copy of a big one (PreviewMesh), with
     * X-Groups = its triangle ranges by painted colour; the model itself when there is no copy.
     */
    public function view(Request $request, ModelFile $modelFile, PreviewMesh $previews): BinaryFileResponse
    {
        abort_unless($modelFile->isReady() && is_file((string) $modelFile->absoluteStlPath()), 404);
        $light = $previews->ofFile($modelFile);

        return MeshResponse::make($request, $light['path'] ?? (string) $modelFile->absoluteStlPath(), $light && $light['groups'] ? ['X-Groups' => (string) json_encode($light['groups'])] : []);
    }

    /** GET /api/files/{uuid}/model.stl — normalised STL for the viewer and for "I have a printer, download". */
    public function stl(ModelFile $modelFile): StreamedResponse
    {
        abort_unless($modelFile->isReady(), 404);
        $path = $modelFile->absoluteStlPath();
        $name = pathinfo($modelFile->original_name, PATHINFO_FILENAME).'.stl';

        return response()->stream(function () use ($path) {
            $fh = fopen($path, 'rb');
            while (! feof($fh)) {
                echo fread($fh, 1024 * 512);
                flush();
            }
            fclose($fh);
        }, 200, [
            'Content-Type' => 'model/stl',
            'Content-Length' => (string) filesize($path),
            'Content-Disposition' => 'inline; filename="'.addslashes($name).'"',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** GET /api/files/{uuid}/model.glb — the coloured preview a generator stored (raw.glb); only to look at, never printed from. */
    public function glb(ModelFile $modelFile): StreamedResponse
    {
        abort_unless($modelFile->isReady(), 404);
        $path = $modelFile->previewGlbPath();
        abort_if($path === null, 404);

        return response()->stream(function () use ($path) {
            $fh = fopen($path, 'rb');
            while (! feof($fh)) {
                echo fread($fh, 1024 * 512);
                flush();
            }
            fclose($fh);
        }, 200, [
            'Content-Type' => 'model/gltf-binary',
            'Content-Length' => (string) filesize($path),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
