<?php

namespace App\Domain\Tools;

use App\Domain\Farm\ColorLimit;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\Palette;
use App\Domain\Farm\StatuePrice;
use App\Domain\Files\PaintedColors;
use App\Engines\Exceptions\EngineException;
use App\Engines\Mesh\StlFile;
use App\Engines\Repair\PythonTool;
use App\Jobs\PaintModel;
use App\Jobs\ProcessModelFile;
use App\Models\AnonymousSession;
use App\Models\FarmPrinterSlot;
use App\Models\ModelFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Colouring a model in the browser (the tool "Vybarvit model", docs/AS.md): a fill of a patch or a body, colours by
 * height, a brush. What the visitor painted comes here as one record over the model's STL and leaves as a 3MF painted
 * the way the slicers save it (engines/python/paint_tool.py). From there on it is an uploaded painted 3MF like any
 * other (App\Domain\Files\PaintedColors, docs/AL.md §14): its colours read, two prices in the calculator, an order by
 * colours, the file itself sliced on one plate. Nothing new for the farm to learn.
 *
 * The record (the "colours" part of a project, docs/AS.md §3), kept with the file as `tool_params.paint`:
 *   v         1
 *   source    the model it was painted over (uuid) and its triangles
 *   palette   ["#rrggbb", …]: a triangle's state is an index into it; 0 = not painted, the model's own colour
 *   heights   [{z: mm above the lowest point, color: state}]: what is not painted takes its band's colour
 *   states    files/<uuid>/paint/states.bin: a byte per source triangle (255 = refined by the brush)
 *   added     files/<uuid>/paint/added.bin (+ added-states.bin): the triangles the brush refined, nine float32 each
 *   report    what the engine made of it: colours with their shares, specks merged, triangles
 *
 * The file's origin is `paint` (not `tool`): everything that asks "is this a painted upload" answers yes for it.
 */
final class ModelPainter
{
    public const KIND = 'paint';

    public const VERSION = 1;

    public const MAX_HEIGHTS = 8;

    public function __construct(private readonly PythonTool $python) {}

    public function available(): bool
    {
        return $this->python->available();
    }

    /** How many colours one model may be painted in: what the farm's biggest changer holds (docs/AL.md §19). */
    public static function maxColors(): int
    {
        return max(2, ColorLimit::farm());
    }

    /**
     * What the page works within.
     *
     * @return array{max_triangles: int, max_triangles_phone: int, max_added: int, brush_triangles: int, brush_triangles_phone: int, max_colors: int, max_heights: int, edge_mm: float, speck_mm2: float, change_minutes: float}
     */
    public static function limits(): array
    {
        $c = (array) config('engines.paint');

        return [
            'max_triangles' => (int) $c['max_triangles'], 'max_triangles_phone' => (int) $c['max_triangles_phone'], 'max_added' => (int) $c['max_added'],
            'brush_triangles' => (int) $c['brush_triangles'], 'brush_triangles_phone' => (int) $c['brush_triangles_phone'],
            'max_colors' => self::maxColors(), 'max_heights' => self::MAX_HEIGHTS,
            'edge_mm' => (float) $c['edge_mm'], 'speck_mm2' => (float) $c['speck_mm2'],
            // what one colour change adds to a print (the calculator's own number, docs/AL.md §14.5): the page says it while painting
            'change_minutes' => (float) config('engines.colors.change_minutes', 2.2),
        ];
    }

    /**
     * The colours offered: the farm's filaments, one tile per colour and finish (docs/AL.md §20), those sitting in a
     * machine first; the sixteen basic colours where there is no farm catalogue.
     *
     * @return list<array{hex: string, name: string, loaded: bool}>
     */
    public static function tiles(Palette $palette): array
    {
        $out = [];
        if ($palette->fromFarm()) {
            foreach ($palette->all() as $c) {
                // a dual, a triple or a rainbow is no colour a face can be painted in (docs/AL.md §27)
                if (isset($c['pattern'])) {
                    continue;
                }
                $key = mb_strtolower($c['name']).'|'.$c['finish'];
                $hex = strtolower((string) $c['hex']);
                // one tile per colour: the spool that is loaded stands for it; the same hex twice is one tile too
                $at = $out[$key] ?? null;
                if ($at === null || (! $at['loaded'] && ! empty($c['loaded']))) {
                    $out[$key] = ['hex' => $hex, 'name' => (string) $c['name'], 'loaded' => ! empty($c['loaded'])];
                }
            }
            $seen = [];
            $out = array_values(array_filter($out, function (array $t) use (&$seen) {
                $new = ! isset($seen[$t['hex']]);
                $seen[$t['hex']] = true;

                return $new;
            }));
            usort($out, fn ($a, $b) => [$b['loaded'], 0] <=> [$a['loaded'], 0]);

            return $out;
        }

        return array_map(fn (array $c) => ['hex' => strtolower($c['hex']), 'name' => $c['name'], 'loaded' => false], Palette::basic());
    }

    /**
     * The record as it is kept: checked against the model and the limits.
     *
     * @param  array<string, mixed>  $record
     * @return array{v: int, triangles: int, palette: list<string>, heights: list<array{z: float, color: int}>}
     *
     * @throws EngineException bad_record | source_changed | too_many_colors
     */
    public static function clean(array $record, int $triangles): array
    {
        if ((int) ($record['v'] ?? 0) !== self::VERSION) {
            throw new EngineException('bad_record');
        }
        if ((int) ($record['triangles'] ?? -1) !== $triangles) {
            throw new EngineException('source_changed');
        }
        $palette = array_values(array_map(fn ($h) => is_string($h) ? strtolower($h) : '', (array) ($record['palette'] ?? [])));
        if (count($palette) < 2 || array_filter($palette, fn ($h) => ! preg_match('/^#[0-9a-f]{6}$/', $h))) {
            throw new EngineException('bad_record');
        }
        if (count($palette) > self::maxColors()) {
            throw new EngineException('too_many_colors');
        }
        $heights = [];
        foreach (array_slice(array_values((array) ($record['heights'] ?? [])), 0, self::MAX_HEIGHTS) as $h) {
            if (! is_array($h) || ! is_numeric($h['z'] ?? null) || ! is_numeric($h['color'] ?? null) || (int) $h['color'] < 0 || (int) $h['color'] >= count($palette) || (float) $h['z'] <= 0) {
                throw new EngineException('bad_record');
            }
            $heights[] = ['z' => round((float) $h['z'], 2), 'color' => (int) $h['color']];
        }
        usort($heights, fn ($a, $b) => $a['z'] <=> $b['z']);

        return ['v' => self::VERSION, 'triangles' => $triangles, 'palette' => $palette, 'heights' => $heights];
    }

    /**
     * A new model file painted as the record says: made in the queue (App\Jobs\PaintModel), the page waits for it.
     *
     * @param  array<string, mixed>  $record
     *
     * @throws EngineException
     */
    public function make(ModelFile $src, array $record, UploadedFile $states, ?UploadedFile $added, ?UploadedFile $addedStates, ?AnonymousSession $session, ?User $user): ModelFile
    {
        $stl = $src->isReady() ? $src->absoluteStlPath() : null;
        if (! $stl || ! is_file($stl)) {
            throw new EngineException('source_gone');
        }
        $limits = self::limits();
        $triangles = StlFile::binaryCount($stl);
        if ($triangles < 1 || $triangles > $limits['max_triangles']) {
            throw new EngineException('too_heavy');
        }
        $clean = self::clean($record, $triangles);
        if ($states->getSize() !== $triangles) {
            throw new EngineException('bad_record');
        }
        $addedCount = 0;
        if ($added) {
            $bytes = (int) $added->getSize();
            if ($bytes < 36 || $bytes % 36 !== 0 || ! $addedStates || (int) $addedStates->getSize() !== intdiv($bytes, 36)) {
                throw new EngineException('bad_record');
            }
            $addedCount = intdiv($bytes, 36);
            // what the brush added and the triangles it split to add them: generous, the engine checks the surface itself
            if ($addedCount > $limits['max_added'] * 2 + 1000) {
                throw new EngineException('too_heavy');
            }
        }

        $uuid = (string) Str::uuid();
        $dir = 'files/'.$uuid;
        $disk = Storage::disk(ModelFile::DISK);
        $disk->putFileAs($dir.'/paint', $states, 'states.bin');
        if ($added && $addedStates) {
            $disk->putFileAs($dir.'/paint', $added, 'added.bin');
            $disk->putFileAs($dir.'/paint', $addedStates, 'added-states.bin');
        }
        $name = Str::slug(pathinfo($src->original_name, PATHINFO_FILENAME)) ?: 'model';
        $file = ModelFile::create([
            'uuid' => $uuid, 'owner_user_id' => $user?->id ?? $src->owner_user_id, 'anonymous_session_id' => $session?->id ?? $src->anonymous_session_id,
            'original_name' => $name.'-barvy.3mf', 'ext' => '3mf', 'mime' => 'model/3mf', 'size_bytes' => 0, 'sha256' => '',
            'storage_path' => $dir.'/original.3mf', 'origin' => self::KIND, 'origin_ref' => $src->uuid, 'status' => ModelFile::STATUS_UPLOADED,
            'tool_params' => ['paint' => $clean + ['source' => $src->uuid, 'added' => $addedCount]],
        ]);
        PaintModel::dispatch($file->id);

        return $file->refresh();
    }

    /**
     * Writes the painted 3MF of a file made by make() (the queue's part). The engine's answer.
     *
     * @return array<string, mixed>
     *
     * @throws EngineException
     */
    public function build(ModelFile $file, ModelFile $src): array
    {
        $record = (array) ($file->tool_params['paint'] ?? []);
        $disk = Storage::disk(ModelFile::DISK);
        $dst = $disk->path($file->storage_path);
        $dir = dirname($dst).'/paint';
        File::ensureDirectoryExists($dir);
        $json = $dir.'/record.json';
        File::put($json, (string) json_encode([
            'triangles' => (int) ($record['triangles'] ?? 0), 'palette' => (array) ($record['palette'] ?? []), 'heights' => (array) ($record['heights'] ?? []),
            'states_file' => $dir.'/states.bin',
            'added_file' => is_file($dir.'/added.bin') ? $dir.'/added.bin' : null, 'added_states_file' => is_file($dir.'/added-states.bin') ? $dir.'/added-states.bin' : null,
            'speck_mm2' => (float) config('engines.paint.speck_mm2', 0.5), 'name' => pathinfo($file->original_name, PATHINFO_FILENAME),
        ]));
        $r = $this->python->runScript('paint_tool.py', ['build', (string) $src->absoluteStlPath(), $dst, '@'.$json], (int) config('engines.paint.timeout', 600));
        if (empty($r['ok']) || ! is_file($dst)) {
            // the reason in words stays in the log; the file carries the code the page has a sentence for
            Log::warning('The painted 3MF could not be written', ['file' => $file->id, 'code' => $r['code'] ?? null, 'error' => mb_substr((string) ($r['error'] ?? ''), 0, 500)]);
            throw new EngineException((string) ($r['code'] ?? 'paint_failed'));
        }

        return $r;
    }

    /**
     * The colours a generated bust, figure or pet prints in when nobody paints it (Roman, 24 Nov 2026: "the base dark, the
     * figure light, the name a third colour; one tick for all in one colour"). The engine told every triangle of the new
     * STL its part (mesh_tool.face_parts: 0 figure, 1 base, 2 raised name; `<stl>.parts`, a byte each); here that becomes a
     * painted file like one coloured by hand – origin `paint`, its own record with `auto` – made in the queue right after
     * its source is ready (process()). The page goes to print with it; the order prints it by its colours, unticked in one.
     * Null when the engine had no parts (no base, an old engine, the switch off) or they do not match the file.
     *
     * @param  array<string, mixed>  $report  the normaliser's answer (ModelNormalizer::$report)
     */
    public function auto(ModelFile $src, array $report): ?ModelFile
    {
        $parts = (string) ($report['parts']['file'] ?? '');
        $counts = array_map('intval', (array) ($report['parts']['counts'] ?? []));
        $triangles = array_sum($counts);
        $ok = config('engines.paint.auto', true) && $parts !== '' && is_file($parts) && ($counts[0] ?? 0) > 0 && ($counts[1] ?? 0) > 0
            && filesize($parts) === $triangles && $triangles <= (int) config('engines.paint.max_triangles');
        $states = $ok ? (string) file_get_contents($parts) : '';
        if ($parts !== '' && is_file($parts)) {
            @unlink($parts);
        }
        if (! $ok) {
            return null;
        }
        // the faceted look is gold on black, like the bear on the owner's picture (docs/X.md): the report says it was made faceted
        $palette = array_values(array_map('strtolower', (array) config(isset($report['lowpoly_faces']) ? 'engines.paint.auto_palette_lowpoly' : 'engines.paint.auto_palette')));
        // a pet: brass gold on black (Roman 12 Dec 2026; copper before), whatever its style
        if (app(StatuePrice::class)->kindOf($src) === 'pet' && ($pet = (array) config('engines.paint.auto_palette_pet')) !== []) {
            $palette = array_values(array_map('strtolower', $pet));
        }
        // a trophy in the colour of its placing (TrophyColors, docs/AX.md §18): the figure and the lettering in it, the base as it was
        if (($figure = TrophyColors::hex($src->tool_params['figure_color'] ?? null)) !== null && count($palette) >= 2) {
            $palette = [$figure, $palette[1], $figure];
        }
        // a name only where there is one, and only when the farm has a machine with three spools: else it goes with the figure
        $named = ($counts[2] ?? 0) > 0 && self::maxColors() >= 3 && count($palette) >= 3;
        // where the raised name is and the colour it prints in, for the coloured preview at once (Roman, 10 Dec 2026: the pet's
        // name on the front of its plinth stayed graphite like the base until the page was opened again)
        $nameRuns = ($counts[2] ?? 0) > 0 ? self::runsOf($states, "\x02") : [];
        if (! $named) {
            $states = str_replace("\x02", "\x00", $states);
            $palette = array_slice($palette, 0, 2);
        }
        $uuid = (string) Str::uuid();
        $dir = 'files/'.$uuid;
        Storage::disk(ModelFile::DISK)->put($dir.'/paint/states.bin', $states);
        $name = Str::slug(pathinfo($src->original_name, PATHINFO_FILENAME)) ?: 'model';
        $file = ModelFile::create([
            'uuid' => $uuid, 'owner_user_id' => $src->owner_user_id, 'anonymous_session_id' => $src->anonymous_session_id,
            'original_name' => $name.'-barvy.3mf', 'ext' => '3mf', 'mime' => 'model/3mf', 'size_bytes' => 0, 'sha256' => '',
            'storage_path' => $dir.'/original.3mf', 'origin' => self::KIND, 'origin_ref' => $src->uuid, 'status' => ModelFile::STATUS_UPLOADED,
            'tool_params' => ['paint' => ['v' => self::VERSION, 'triangles' => $triangles, 'palette' => $palette, 'heights' => [], 'source' => $src->uuid, 'added' => 0, 'auto' => true]],
        ]);
        $name = $nameRuns !== [] && count($nameRuns) <= self::NAME_RUNS_MAX ? ['hex' => $palette[$named ? 2 : 0], 'runs' => $nameRuns] : null;
        $src->forceFill(['tool_params' => array_filter(['auto_paint' => $uuid, 'auto_name' => $name]) + (array) $src->tool_params])->save();

        return $file;
    }

    /** More runs than this are no raised name but a scattered part (nothing is sent: the name stays as the base). */
    public const NAME_RUNS_MAX = 2000;

    /**
     * The triangles of one part as runs [from, to) in the order of the STL (`$states`: a byte per triangle).
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function runsOf(string $states, string $byte): array
    {
        $runs = [];
        $n = strlen($states);
        for ($at = strpos($states, $byte); $at !== false && $at < $n; $at = strpos($states, $byte, $end)) {
            $end = $at + strspn($states, $byte, $at);
            $runs[] = [$at, $end];
            if ($end >= $n) {
                break;
            }
        }

        return $runs;
    }

    /**
     * The raised name of a generated model in the colour it prints in (auto()), for the coloured preview: the viewer draws the
     * base in graphite and the name would be lost in it. Null for a model without a name or made before 10 Dec 2026.
     *
     * @return array{hex: string, runs: list<array{0: int, 1: int}>}|null
     */
    public static function nameOf(ModelFile $f): ?array
    {
        $params = is_array($f->tool_params) ? $f->tool_params : [];
        if (! array_key_exists('auto_name', $params) && is_string($params['auto_paint'] ?? null)) {
            // a model made before the name was kept: read once from its painted twin (its parts, a byte a triangle in the
            // order of this STL) and kept; false = looked, nothing to draw
            $params['auto_name'] = self::nameFromTwin($params['auto_paint']) ?? false;
            $f->forceFill(['tool_params' => $params])->saveQuietly();
        }
        $n = $params['auto_name'] ?? null;

        return is_array($n) && is_string($n['hex'] ?? null) && is_array($n['runs'] ?? null) && $n['runs'] !== [] ? $n : null;
    }

    /** @return array{hex: string, runs: list<array{0: int, 1: int}>}|null */
    private static function nameFromTwin(string $uuid): ?array
    {
        $twin = ModelFile::where('uuid', $uuid)->first();
        $palette = $twin ? array_values((array) ($twin->tool_params['paint']['palette'] ?? [])) : [];
        $disk = Storage::disk(ModelFile::DISK);
        $path = 'files/'.$uuid.'/paint/states.bin';
        // a name is kept in its own state only when it prints in a third colour; else it went with the figure (auto())
        if (count($palette) < 3 || ! is_string($palette[2]) || ! $disk->exists($path)) {
            return null;
        }
        $runs = self::runsOf((string) $disk->get($path), "\x02");

        return $runs !== [] && count($runs) <= self::NAME_RUNS_MAX ? ['hex' => strtolower($palette[2]), 'runs' => $runs] : null;
    }

    /**
     * A generated file handed to the queue: processed, then (when the engine gave its parts) its painted twin written
     * from it (auto()). The twin needs its source ready, so the two jobs go one after the other.
     *
     * @param  array<string, mixed>  $report
     */
    public static function process(ModelFile $file, array $report): void
    {
        $twin = null;
        try {
            $twin = app(self::class)->auto($file, $report);
        } catch (\Throwable $e) {
            Log::warning('The automatic colours could not be prepared', ['file' => $file->id, 'error' => $e->getMessage()]);
        }
        if ($twin) {
            Bus::chain([new ProcessModelFile($file->id), new PaintModel($twin->id)])->dispatch();

            return;
        }
        ProcessModelFile::dispatch($file->id);
    }

    /**
     * The filament colours a generated model goes to print in (its twin's palette, auto()): the figure, the base and the
     * raised name, for the page's "as we print it" look (Roman, 12 Dec 2026: the page showed the photo's colours, the
     * order a statuette in one filament). Null for a model without a twin.
     *
     * @return array{figure: string, base: string, name: string|null}|null
     */
    public static function lookOf(ModelFile $f): ?array
    {
        $palette = array_values((array) (self::twinOf($f)?->tool_params['paint']['palette'] ?? []));
        if (count($palette) < 2 || ! is_string($palette[0]) || ! is_string($palette[1])) {
            return null;
        }

        return ['figure' => $palette[0], 'base' => $palette[1], 'name' => is_string($palette[2] ?? null) ? $palette[2] : null];
    }

    /**
     * The colours the figure may be had in on its page: the spools offered now that a machine of two colours or more
     * holds (the base keeps its own), without the base's colour itself.
     *
     * @return list<array{id: int, name: string, hex: string}>
     */
    public static function figureColours(?string $baseHex = null): array
    {
        $orders = app(OrderService::class);
        // the page asks before a model is there: the base of every statuette made here is the palettes' black
        $baseHex ??= (string) (config('engines.paint.auto_palette')[1] ?? '#1b1b1d');
        $out = [];
        foreach ($orders->offeredColors() as $r) {
            $hex = strtolower((string) $r['color']->hex);
            if (! preg_match('/^#[0-9a-f]{6}$/', $hex) || $r['color']->isPatterned() || Palette::distance($hex, $baseHex) < 8) {
                continue;
            }
            // one dot per shade: the same red of three makers' spools was three dots (the live page, 12 Dec 2026: 45 dots)
            if (collect($out)->contains(fn (array $o) => Palette::distance($o['hex'], $hex) < 6)) {
                continue;
            }
            // a machine of two colours that holds the base's colour too (Roman, 12 Dec 2026: "do those machines have black
            // for the base?" – three did not, and red would have stood on a green base); anthracite passes for black
            $holdsBase = fn ($s): bool => $s->printer->colorLimit() >= 2 && FarmPrinterSlot::with('color')
                ->where('farm_printer_id', $s->farm_printer_id)->where('enabled', true)->whereNotNull('farm_color_id')->where('id', '!=', $s->id)->get()
                ->contains(fn (FarmPrinterSlot $x) => $x->color && $x->mayOffer() && Palette::distance((string) $x->color->hex, $baseHex) < 12);
            if (! $orders->firstsAcross($r['slot'])->contains($holdsBase)) {
                continue;
            }
            $out[] = ['id' => (int) $r['color']->id, 'name' => (string) $r['color']->displayName(), 'hex' => $hex];
        }

        return $out;
    }

    /**
     * The same model with its figure in another filament colour (the page's colour dots): a new twin of the same parts
     * with that colour first in its palette; a name that went with the figure goes with it again. The model then goes to
     * print with this twin, and the order takes the spools nearest to its colours as it does for any painted file. The
     * twin of that palette made before is taken again. Null when the model has no twin to take the parts from.
     */
    public function recolour(ModelFile $src, string $hex): ?ModelFile
    {
        $hex = strtolower($hex);
        $twin = self::twinOf($src);
        $paint = (array) ($twin?->tool_params['paint'] ?? []);
        $old = array_values(array_map('strtolower', (array) ($paint['palette'] ?? [])));
        $states = $twin ? 'files/'.$twin->uuid.'/paint/states.bin' : '';
        if (! $twin || count($old) < 2 || ! preg_match('/^#[0-9a-f]{6}$/', $hex) || ! Storage::disk(ModelFile::DISK)->exists($states)) {
            return null;
        }
        $palette = $old;
        $palette[0] = $hex;
        if (isset($old[2]) && $old[2] === $old[0]) {
            $palette[2] = $hex;
        }
        if ($palette === $old) {
            return $twin;
        }
        $file = ModelFile::where('origin', self::KIND)->where('origin_ref', $src->uuid)->where('status', '!=', ModelFile::STATUS_FAILED)->latest('id')->get()
            ->first(fn (ModelFile $f) => ! empty($f->tool_params['paint']['auto']) && array_values(array_map('strtolower', (array) ($f->tool_params['paint']['palette'] ?? []))) === $palette
                && Storage::disk(ModelFile::DISK)->exists('files/'.$f->uuid.'/paint/states.bin'));
        if (! $file) {
            $uuid = (string) Str::uuid();
            Storage::disk(ModelFile::DISK)->put('files/'.$uuid.'/paint/states.bin', (string) Storage::disk(ModelFile::DISK)->get($states));
            $file = ModelFile::create([
                'uuid' => $uuid, 'owner_user_id' => $src->owner_user_id, 'anonymous_session_id' => $src->anonymous_session_id,
                'original_name' => $twin->original_name, 'ext' => '3mf', 'mime' => 'model/3mf', 'size_bytes' => 0, 'sha256' => '',
                'storage_path' => 'files/'.$uuid.'/original.3mf', 'origin' => self::KIND, 'origin_ref' => $src->uuid, 'status' => ModelFile::STATUS_UPLOADED,
                'tool_params' => ['paint' => ['palette' => $palette] + array_diff_key($paint, ['report' => true])],
            ]);
            PaintModel::dispatch($file->id);
        }
        $params = (array) $src->tool_params;
        $params['auto_paint'] = $file->uuid;
        if (is_array($params['auto_name'] ?? null) && strtolower((string) ($params['auto_name']['hex'] ?? '')) === $old[0]) {
            $params['auto_name']['hex'] = $hex;
        }
        $src->forceFill(['tool_params' => $params])->save();

        return $file;
    }

    /** The painted twin a generated model goes to print with (auto()), unless it failed. Null when it has none. */
    public static function twinOf(ModelFile $f): ?ModelFile
    {
        $uuid = is_array($f->tool_params) ? ($f->tool_params['auto_paint'] ?? null) : null;
        $twin = is_string($uuid) ? ModelFile::where('uuid', $uuid)->first() : null;

        return $twin && $twin->status !== ModelFile::STATUS_FAILED ? $twin : null;
    }

    /** A model coloured here: the record it was painted by and what came of it, for the pages. Null for any other file. */
    public static function report(ModelFile $f): ?array
    {
        if ($f->origin !== self::KIND || ! is_array($f->tool_params['paint'] ?? null)) {
            return null;
        }
        $p = $f->tool_params['paint'];

        return ['source' => $p['source'] ?? null, 'palette' => $p['palette'] ?? [], 'heights' => $p['heights'] ?? [], 'report' => $p['report'] ?? null,
            // the colours were written but could not be read back: the model would print in one colour
            'lost' => $f->status === ModelFile::STATUS_READY && PaintedColors::printed($f) === []];
    }

    /** The address where a ready model is coloured (this file as the one to paint), null when the tool is not open to the visitor. */
    public static function urlFor(ModelFile $f, ?User $user): ?string
    {
        // a faceted figure has no texture and its colours are fixed (gold, black, gold): nothing to colour by hand
        if (! $f->isReady() || $f->isLowpoly() || in_array($f->origin, ['portfolio', 'catalog'], true) || ! ToolVisibility::canOpen($user, self::KIND)) {
            return null;
        }

        return route('tools.paint', ['from' => $f->uuid]);
    }
}
