<?php

namespace App\Http\Controllers\Api;

use App\Domain\Calculation\BigModel;
use App\Domain\Farm\FigureMinSize;
use App\Domain\Farm\Palette;
use App\Domain\Farm\ProductPrice;
use App\Domain\Files\DownloadGate;
use App\Domain\Files\PaintedColors;
use App\Domain\Files\ProcessingTime;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\ModelCheck;
use App\Domain\Tools\ModelEditor;
use App\Domain\Tools\ModelPainter;
use App\Domain\Tools\MoldGenerator;
use App\Domain\Tools\ParametricGenerator;
use App\Engines\Converter\ConverterChain;
use App\Engines\Mesh\PreviewMesh;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessModelFile;
use App\Models\ModelFile;
use App\Support\MeshResponse;
use App\Support\Track;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UploadController extends Controller
{
    /** POST /api/uploads — multipart "file" (+ optional browser geometry). Returns the model file descriptor. */
    public function store(Request $request, ConverterChain $converters): JsonResponse
    {
        $maxKb = (int) config('uploads.max_mb', 120) * 1024;

        try {
            $request->validate([
                'file' => ['required', 'file', 'max:'.$maxKb],
                'volume_mm3' => ['nullable', 'numeric', 'min:0'],
                'area_mm2' => ['nullable', 'numeric', 'min:0'],
            ]);
        } catch (ValidationException $e) {
            // an upload that began and was refused is a step of the funnel (docs/AN.md §9): the size over the limit, or no file at all
            Track::event('failed', null, ['step' => 'upload', 'kind' => $request->hasFile('file') ? 'too_big' : 'missing']);
            throw $e;
        }

        $file = self::accept($request->file('file'), $request, $converters);

        return response()->json(['file' => self::describe($file)], 201);
    }

    /**
     * A model file as the calculator takes it: checked by its extension, stored, processed and measured. The home page's
     * router hands its 3D file in here too (App\Domain\Intake\IntakeService, docs/AN.md §22), so both ways are one.
     *
     * @throws ValidationException a format the converters do not read
     */
    public static function accept(UploadedFile $upload, Request $request, ConverterChain $converters): ModelFile
    {
        $formats = $converters->inputFormats();
        $ext = strtolower($upload->getClientOriginalExtension());
        if (! in_array($ext, $formats, true)) {
            Track::event('failed', null, ['step' => 'upload', 'kind' => 'format']);
            throw ValidationException::withMessages(['file' => __('upload.unsupported', ['formats' => strtoupper(implode(', ', $formats))])]);
        }

        $uuid = (string) Str::uuid();
        $dir = 'files/'.$uuid;
        $storedName = 'original.'.$ext;
        Storage::disk(ModelFile::DISK)->putFileAs($dir, $upload, $storedName);
        $abs = Storage::disk(ModelFile::DISK)->path($dir.'/'.$storedName);

        $file = ModelFile::create([
            'uuid' => $uuid,
            'owner_user_id' => $request->user()?->id,
            'anonymous_session_id' => $request->attributes->get('anon_session')?->id,
            'original_name' => mb_substr($upload->getClientOriginalName(), 0, 255),
            'ext' => $ext,
            'mime' => $upload->getClientMimeType(),
            'size_bytes' => $upload->getSize(),
            'sha256' => hash_file('sha256', $abs),
            'storage_path' => $dir.'/'.$storedName,
            'status' => ModelFile::STATUS_UPLOADED,
        ]);

        ProcessModelFile::dispatch($file->id);
        Track::event('upload', $file, ['kind' => $ext]);
        self::measure($file->refresh());

        return $file;
    }

    public function show(ModelFile $modelFile): JsonResponse
    {
        self::measure($modelFile);

        return response()->json(['file' => self::describe($modelFile)]);
    }

    /** Its owner sees the model ready (an upload, a tool's output, a generated model) or failed: measured once (docs/AJ.md). */
    public static function measure(ModelFile $file): void
    {
        $kind = $file->origin === 'tool' ? 'tool' : $file->kind();
        if ($file->status === ModelFile::STATUS_READY) {
            Track::outcome('model_ready', $file, array_filter(['kind' => $kind, 'tool' => $file->origin === 'tool' ? $file->kind() : null]));
        } elseif ($file->status === ModelFile::STATUS_FAILED) {
            Track::outcome('failed', $file, ['step' => 'model', 'kind' => $kind]);
        }
    }

    /** Products that consist of several printed parts offer each one as its own download. */
    private static function partsOf(ModelFile $f): array
    {
        return $f->parts();
    }

    /**
     * For each colour of a design the spool of our farm nearest to it. Nothing is decided by it: the farm's own page
     * ticks the spools and lets the customer change them. Empty on a site without the farm's catalogue.
     *
     * @return list<array{hex: string, spool: array<string, mixed>}>
     */
    private static function nearestOf(ModelFile $f): array
    {
        $out = [];
        foreach ($f->designColors() as $hex) {
            if ($spool = app(Palette::class)->nearestSpool($hex)) {
                $out[] = ['hex' => $hex, 'spool' => $spool];
            }
        }

        return $out;
    }

    /** The tool page this design came from; the page reopens with the same settings. Our own geometry, so changing it costs nothing. */
    public static function toolOf(ModelFile $f): ?array
    {
        $route = 'tools.'.(in_array($f->origin_ref, ['lithophane', 'relief'], true) ? 'relief' : $f->origin_ref);
        if ($f->origin !== 'tool' || ! is_array($f->tool_params) || ! Route::has($route)) {
            return null;
        }
        // older reliefs stored only the stand flag: nothing to reopen
        if ($route === 'tools.relief' && ! isset($f->tool_params['mode'])) {
            return null;
        }

        // parts in different colours that lie in one body (a medal's motif flush in it, a coaster's rim): the calculation's
        // preview asks for the pieces once and paints each in its part's colour (a design with stored pieces has them already)
        $hexes = array_unique(array_filter(array_map(fn ($c) => is_array($c) && preg_match('/^#[0-9a-f]{6}$/i', (string) ($c['hex'] ?? '')) ? strtolower($c['hex']) : null, (array) ($f->tool_params['part_colors'] ?? []))));
        $pieces = count($hexes) >= 2 && isset(ParametricGenerator::FIELDS[$f->origin_ref]) && empty($f->tool_params['pieces']) ? route('api.tools.param.pieces', $f->uuid) : null;

        return ['kind' => $f->origin_ref, 'family' => ParametricGenerator::FAMILY[$f->origin_ref] ?? null, 'params' => $f->tool_params, 'url' => route($route, ['from' => $f->uuid]), 'pieces_url' => $pieces];
    }

    public static function describe(ModelFile $f): array
    {
        return [
            'uuid' => $f->uuid,
            'name' => $f->original_name,
            'ext' => $f->ext,
            'size' => $f->size_bytes,
            'status' => $f->status,
            // while it is processed: convert (the model and its colours read), analyse (ProcessModelFile)
            'step' => $f->status === ModelFile::STATUS_PROCESSING ? ($f->timings['step'] ?? null) : null,
            // … and how long that usually takes, in seconds (null: nobody knows)
            'eta_s' => in_array($f->status, [ModelFile::STATUS_UPLOADED, ModelFile::STATUS_PROCESSING], true) ? ProcessingTime::expected($f) : null,
            'error' => $f->error,
            'bbox' => $f->bbox,
            'volume_mm3' => $f->volume_mm3,
            ...($f->origin === 'generated' && ($sizes = app(ProductPrice::class)->sizes($f)) ? ['product_prices' => $sizes] : []),
            // a figure with a thin leg or neck is offered from the size where it holds (the longest side in mm; FigureMinSize)
            ...(($least = FigureMinSize::mm($f)) !== null ? ['min_size_mm' => $least, 'thin_mm' => FigureMinSize::thinMm($f)] : []),
            'area_mm2' => $f->area_mm2,
            'triangles' => $f->triangles ?? (BigModel::triangles($f) ?: null),   // right after the upload: the binary STL header
            // millions of triangles (thinned before the slice, docs/AL.md §10.11) or a slice that took over a minute last time: the
            // calculator shows the estimate with a range and no slice, the order page slices after the choices (TODO #41)
            'big_model' => BigModel::is($f),
            // a box with its lid is two bodies on one plate by design, not a defect
            // a box with its lid, or the two halves of a mold, are two bodies on one plate by design, not a defect
            'issues' => array_values(array_diff($f->mesh_report['issues'] ?? [], self::partsOf($f) || in_array($f->kind(), ['logo', 'qr', 'stamp', 'mold'], true) || ! empty($f->tool_params['stand']) ? ['multiple_shells'] : [])),
            // casting mold: what the tool measured (box size, resin needed, undercuts)
            'mold' => $f->kind() === 'mold' && isset($f->tool_params['report']) ? $f->tool_params['report'] + (MoldGenerator::castPath($f, 'cast.stl') ? [
                // undercuts were filled: the shape that will really be cast, to look at
                'cast_url' => route('api.files.mold.cast', [$f->uuid, 'cast.stl']), 'cast_flags_url' => route('api.files.mold.cast', [$f->uuid, 'cast.bin']),
            ] : []) : null,
            // repaired model: what was wrong, what was done, what is left
            'repair' => $f->kind() === 'repaired' ? ($f->tool_params['report'] ?? null) : null,
            // a model edited here (split, scaled…): what the tool did, and while it works, the phase it is in
            'edit' => ModelEditor::report($f),
            // a map made here: its notes (the scale, the data's date) and, while it is built, the phase it is in
            'map' => MapBuilder::report($f),
            'parts' => self::partsOf($f),
            // a 3MF painted in colours (docs/AL.md §14): the colours by area (share 0..1, small ones merged into their body),
            // the preview's triangle ranges by colour on stl_url, the counts; null without colours
            'colors' => ($painted = PaintedColors::describe($f))['colors'] ?? null,
            'groups' => $painted['groups'] ?? null,
            'colors_info' => $painted['info'] ?? null,
            // a model coloured here (docs/AS.md): what it was painted by; and for any model, where it can be coloured (null: not offered)
            'paint' => ModelPainter::report($f),
            'paint_url' => ModelPainter::urlFor($f, auth()->user()),
            // a generated bust or pet goes to print painted in its parts' colours (figure, base, name): that file (ModelPainter::auto)
            'print_uuid' => ModelPainter::twinOf($f)?->uuid,
            // … and the filament colours it prints in (figure, base, name), for the page's "as we print it" look
            'print_look' => ModelPainter::lookOf($f),
            // "send me my bust": a visitor without an account keeps a model from a photo by e-mail (ModelLeadController)
            'keep_url' => $f->origin === 'generated' && ! auth()->check() && $f->owner_user_id === null
                && $f->anonymous_session_id !== null && $f->anonymous_session_id === request()->attributes->get('anon_session')?->id ? route('api.files.keep', $f->uuid) : null,
            // lets the tool page reopen this design ("edit" from the calculator)
            'tool' => self::toolOf($f),
            // built face down (flush colours, a medal's flush motif): the preview shows it turned over, motif up (docs/AN.md §26 C)
            'face_down' => $f->printsFaceDown(),
            // the design is drawn in free colours: which of our spools each one would be printed from (shown beside "print it with us")
            'nearest' => self::nearestOf($f),
            'stl_url' => $f->stl_path ? route('api.files.stl', $f->uuid) : null,
            // a generated model is downloaded after signing in (DownloadGate): the button then leads to the registration
            'download_needs_account' => DownloadGate::refused($f, auth()->user()),
            // what the viewer loads of a big model: a light copy of it (PreviewMesh); null = stl_url
            'view_url' => app(PreviewMesh::class)->wantsFile($f) ? route('api.files.view', $f->uuid).'?v='.MeshResponse::version($f->absoluteStlPath()) : null,
            // the coloured look of a generated model (raw.glb with the texture), for the viewer only; null when there is none or it is too big
            'glb_url' => $f->glbOffered() ? route('api.files.glb', $f->uuid) : null,
            // the viewer sends a still of those colours once (the print's video shows the design so; raw.glb goes after a few days)
            'shot_url' => $f->glbOffered() && $f->colourShot(1080, 1920) === null ? route('api.files.shot', $f->uuid) : null,
            // where that GLB lies over the STL, exactly (4x4 row-major) and the height the figure stands on its base; null for older files: the browser estimates
            'glb_matrix' => ($glbFit = $f->glbOffered() ? $f->glbFit() : null)['matrix'] ?? null,
            'glb_base_top_z' => $glbFit['base_top_z'] ?? null,
            // the planes the body was cut by (a classic bust's arms), the coloured model is cut by them too
            'glb_clip' => $glbFit['clip'] ?? [],
            // the steps of a pet base under paws that stood higher: drawn as the base, not in the animal's colours
            'glb_risers' => $glbFit['risers'] ?? [],
            // the raised name below the base's top: its triangles on stl_url and the colour it prints in, drawn so at once
            'glb_name' => $glbFit ? ModelPainter::nameOf($f) : null,
            'kind' => $f->kind(),
            'check' => ModelCheck::report($f),
            'hints' => $f->printHints(),
            'generation' => $f->generationInfo(),
        ];
    }
}
