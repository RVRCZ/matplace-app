<?php

namespace App\Domain\Generation;

use App\Domain\Tools\ModelPainter;
use App\Domain\Tools\TrophyColors;
use App\Domain\Tools\TrophyMaker;
use App\Domain\Tools\TrophySideRefused;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A generated bust or figure keeps its closed body without a base next to the printable file (source.stl).
 * Another base, another name or a turned front is then a few seconds of geometry, not a new paid generation.
 */
final class PedestalChanger
{
    /** `oval` (9 Dec 2026): the pet's oval under a bust or a figure too (mesh_tool.oval_axes), a plain base without a name like the round one. */
    public const TYPES = ['classic', 'classic_round', 'classic_stem', 'socle', 'antique', 'cut', 'round', 'oval', 'square', 'hexagon', 'column', 'plaque', 'none'];

    /**
     * Finishes of a sculptor's bust: they shape the chest too, so they are offered for busts first. The three classic
     * ones (the owner's picture of three busts, 17 Nov 2026, in its order middle, right, left) cut the arms away by
     * two flat faces and stand on a rounded-square block, on a round disc, or rounded on a stem with a round foot.
     * Which of them the bust page offers and starts with is the owner's choice (BustStyles, /admin/ai).
     */
    public const BUST_STYLES = ['classic', 'classic_round', 'classic_stem', 'socle', 'antique', 'cut'];

    /** Bases that carry a name; only the plinth has room for a dedication below it (the block of a classic bust is too low for a second line). */
    public const NAMED = ['classic', 'classic_round', 'classic_stem', 'socle', 'antique', 'plaque'];

    public const DEDICATED = ['plaque'];

    /**
     * Whether this base carries two lines: the plaque always; every other base but "none" when the figure was made for a trophy
     * (description.trophy, docs/AX.md §8 and §12: there they are plinths with the lines, mesh_tool.trophy_plinth).
     */
    public static function lined(string $type, bool $trophy = false): bool
    {
        return in_array($type, self::DEDICATED, true) || ($trophy && in_array($type, self::TROPHY_LINED, true));
    }

    /** The bases that carry the two lines only under a trophy; `round_plate` exists only there (without `trophy` the engine makes the plain round one). */
    public const TROPHY_LINED = ['square', 'round', 'round_plate', 'hexagon', 'column'];

    public const FRONTS = ['keep', 'left', 'right', 'back'];

    /**
     * The bases of a pet figurine (engines/python/pet_kind.py): they follow the footprint of four paws, not the
     * circle round a chest. The three bases carry the pet's name, the plinth a dedication too; "none" is the figure on
     * its own paws, the soles cut flat (Roman, 17 Oct 2026).
     */
    public const PET_TYPES = ['oval', 'round', 'plaque', 'none'];

    /**
     * Where the name stands on the base of a pet: the generator's front is the side the photo was taken from, not always
     * the animal's face, so the customer may say. "auto": along the flank of a long animal, in front of a compact one.
     */
    public const PET_NAME_SIDES = ['auto', 'front', 'right', 'back', 'left'];

    /** Under this a leg or a tail breaks: the page warns below it (the same number as SAFE_MM in pet_kind.py). */
    public const PET_SAFE_MM = 2.5;

    /** How far the figure is lowered into the base, in percent of its height. */
    public const SINKS = [0, 10, 20, 30];

    /** Where the chest is cut, as a shift of the automatic line in percent of the height (+ keeps more of the figure, - cuts higher). */
    public const CUT_SHIFTS = [-20, -10, 0, 10, 20];

    /** How far the bust leans before it is cut, in degrees (+ towards the front, - back). */
    public const PITCHES = [-15, -10, -5, 0, 5, 10, 15];

    /** The faceted look: how many triangles the figure gets (the slider "Hrubost"; fewer = more angular) and where it starts. */
    public const FACES_MIN = 300;

    public const FACES_MAX = 3000;

    public const FACES_DEFAULT = 2500;

    /** The tallest base the sliders and the server take (mm). */
    public const HEIGHT_MAX = 60;

    /**
     * Where the base of a bust ends in the height of the bust (engines/python/mesh_tool.BUST_STYLES, measured on a
     * 100 mm bust: the chest is about 85 % of what is asked for) - only to place the slider before there is a model.
     */
    private const SHAPED_SHARE = ['classic' => 0.11, 'classic_round' => 0.085, 'classic_stem' => 0.16, 'socle' => 0.35, 'antique' => 0.25];

    public function __construct(private readonly ModelNormalizer $normalizer) {}

    /**
     * The slider "height of the base": [min, max, auto] in mm for this base, or null for a base without a height (none,
     * cut). `auto` is the height the base has without a say (measured on a made model, else estimated from the size
     * asked for). The model's height is the figure's; the base comes on top of it.
     *
     * @return array{min: float, max: float, auto: float}|null
     */
    public static function heightRange(bool $pet, string $type, float $target, ?float $measuredAuto = null): ?array
    {
        $low = max(3.0, $target * 0.05);
        $auto = match (true) {
            in_array($type, ['none', 'cut'], true) => null,
            $type === 'plaque' => $pet ? max(12.0, 0.13 * $target) : max(12.0, $low * 2.6),
            $type === 'column' => $low * 2.2,
            isset(self::SHAPED_SHARE[$type]) => 0.85 * $target * self::SHAPED_SHARE[$type],
            default => $pet ? max(4.0, 0.05 * $target) : $low,
        };
        if ($auto === null) {
            return null;
        }
        $auto = $measuredAuto !== null && $measuredAuto > 0 ? $measuredAuto : $auto;
        // a base of a bust keeps its proportions: the foot may be 60 to 160 % of its height, else the band or the tablet would not fit
        [$min, $max] = isset(self::SHAPED_SHARE[$type]) ? [0.6 * $auto, 1.6 * $auto] : [$type === 'plaque' ? 8.0 : 2.0, 40.0];

        return ['min' => round($min, 1), 'max' => round($max, 1), 'auto' => round($auto, 1)];
    }

    /** What the sliders of a figure's page need about the height: the range, and the customer's own value (null = automatic). */
    private function heightState(GenerationRequest $req, ModelFile $f, bool $pet, string $type): array
    {
        $own = is_array($f->tool_params) ? $f->tool_params : [];
        $d = (array) $req->description;
        $target = (float) ($req->target_mm ?: config('ai.default_target_mm', 80));
        $measured = $own['pedestal_auto_mm'] ?? $d['pedestal_auto_mm'] ?? null;
        $range = self::heightRange($pet, $type, $target, $measured !== null ? (float) $measured : null);
        $asked = array_key_exists('pedestal_h', $own) ? $own['pedestal_h'] : ($d['pedestal_h'] ?? null);

        return [
            'pedestal_h' => $asked !== null && (float) $asked > 0 ? (float) $asked : null,
            'height' => $range,
            // the height the base has now (after the figure was scaled), when the normaliser said it
            'height_now' => isset($own['pedestal_h_mm']) ? (float) $own['pedestal_h_mm'] : (isset($d['pedestal_h_mm']) ? (float) $d['pedestal_h_mm'] : null),
        ];
    }

    /** The faceted look of a file: its style and how many triangles the figure has. */
    private function lookState(GenerationRequest $req, ModelFile $f): array
    {
        $own = is_array($f->tool_params) ? $f->tool_params : [];
        $lowpoly = ($req->description['style'] ?? null) === 'lowpoly';

        return ['base_grown' => (bool) ($own['base_grown_for_stability'] ?? $req->description['base_grown_for_stability'] ?? false), 'lowpoly' => $lowpoly, 'faces' => $lowpoly ? (int) ($req->description['faces'] ?? self::FACES_DEFAULT) : null,
            'faces_made' => isset($own['lowpoly_faces']) ? (int) $own['lowpoly_faces'] : (isset($req->description['lowpoly_faces']) ? (int) $req->description['lowpoly_faces'] : null),
            // the figure could not be made faceted (a shape the collapse of edges would have torn): it stays smooth, the page says so
            'lowpoly_error' => $lowpoly ? ($own['lowpoly_error'] ?? $req->description['lowpoly_error'] ?? null) : null];
    }

    /** The base of a pet figurine and what was measured on it; null for every other file. */
    public function petState(ModelFile $f): ?array
    {
        $req = $this->request($f);
        if (! $req || ($req->description['kind'] ?? null) !== 'pet') {
            return null;
        }
        $own = is_array($f->tool_params) ? $f->tool_params : [];
        $type = $own['pedestal'] ?? $req->description['pedestal'] ?? 'oval';
        $thin = $own['thinnest_mm'] ?? $req->description['thinnest_mm'] ?? null;

        return [
            'style' => (string) ($req->description['style'] ?? 'realistic'),
            'type' => in_array($type, self::PET_TYPES, true) ? $type : 'oval',
            'name' => (string) ($own['name'] ?? $req->description['pedestal_name'] ?? ''),
            'dedication' => (string) ($own['dedication'] ?? $req->description['pedestal_dedication'] ?? ''),
            'name_side' => (string) ($own['name_side'] ?? $req->description['name_side'] ?? 'auto'),
            'with_person' => ! empty($req->description['with_person']),
            'thinnest_mm' => $thin !== null ? (float) $thin : null,
            'safe_mm' => self::PET_SAFE_MM,
            // legs that came out without a paw (pet_kind.stumps): the figure is the same under every base, so the request's count holds
            'stumps' => (int) ($req->description['stumps'] ?? 0),
        ] + $this->heightState($req, $f, true, $type) + $this->lookState($req, $f);
    }

    /**
     * Another base or another name under a pet figurine, from the figure kept beside the file: no new generation.
     *
     * @param  array{type: string, name?: ?string, dedication?: ?string, name_side?: ?string, pedestal_h?: float|int|string|null}  $pedestal  pedestal_h: the height of the base in mm, nothing = the automatic one
     *
     * @throws \RuntimeException when the base cannot be joined to the figure
     */
    public function changePet(ModelFile $f, array $pedestal): ModelFile
    {
        $req = $this->request($f);
        $now = $this->petState($f);
        if (! $req || $now === null) {
            throw new \InvalidArgumentException('not a pet figurine');
        }
        $disk = Storage::disk(ModelFile::DISK);
        $source = dirname($disk->path($f->storage_path)).'/source.stl';
        if (! is_file($source)) {
            throw new \RuntimeException('pedestal_failed');
        }
        $uuid = (string) Str::uuid();
        $rel = 'files/'.$uuid.'/original.stl';
        $abs = $disk->path($rel);
        File::ensureDirectoryExists(dirname($abs));
        $newSource = dirname($abs).'/source.stl';
        // a miniature stands on its disc; the other two looks take any of the three
        $type = $now['style'] === 'miniature' ? 'round' : (in_array($pedestal['type'], self::PET_TYPES, true) ? $pedestal['type'] : 'oval');
        $name = mb_substr(trim((string) ($pedestal['name'] ?? '')), 0, 24);
        $dedication = $type === 'plaque' ? mb_substr(trim((string) ($pedestal['dedication'] ?? '')), 0, 40) : '';
        $side = in_array($pedestal['name_side'] ?? '', self::PET_NAME_SIDES, true) ? (string) $pedestal['name_side'] : $now['name_side'];
        $high = $this->askedHeight($pedestal['pedestal_h'] ?? null, true, $type, (float) ($req->target_mm ?: config('ai.default_target_mm', 80)));
        try {
            $this->normalizer->toPrintableStl($source, $abs, (float) ($req->target_mm ?: config('ai.default_target_mm', 80)), false, ['pedestal', 'solid'], array_filter([
                'pet' => true, 'pedestal' => $type, 'name' => $name ?: null, 'dedication' => $dedication ?: null, 'name_side' => $side !== 'auto' ? $side : null, 'source_out' => $newSource,
                'ped_h' => $high,
                // the stored figure is faceted already; the style travels so that the report says so (the painted twin is gold and black)
                'style' => $now['lowpoly'] ? 'lowpoly' : null, 'faces' => $now['lowpoly'] ? $now['faces'] : null,
                'person' => $now['with_person'] ? true : null,
                'parts' => config('engines.paint.auto', true) ? true : null,
            ]));
        } catch (\Throwable $e) {
            File::deleteDirectory(dirname($abs));
            throw new \RuntimeException('pedestal_failed', 0, $e);
        }
        $report = $this->normalizer->report;
        $glbFit = $this->normalizer->glbFitFrom($this->glbOf($f), 'to_source');
        if (! is_file($abs) || ! is_file($newSource) || ($report['pedestal'] ?? null) !== $type) {
            File::deleteDirectory(dirname($abs));
            throw new \RuntimeException('pedestal_failed');
        }
        $new = ModelFile::create([
            'uuid' => $uuid, 'owner_user_id' => $f->owner_user_id, 'anonymous_session_id' => $f->anonymous_session_id,
            'original_name' => $f->original_name, 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => filesize($abs), 'sha256' => hash_file('sha256', $abs),
            'storage_path' => $rel, 'origin' => 'generated', 'origin_ref' => $f->origin_ref, 'status' => ModelFile::STATUS_UPLOADED,
            'tool_params' => ['pedestal' => $type, 'name' => $name, 'dedication' => $dedication, 'name_side' => $side, 'pedestal_h' => $high] + $this->measured($report) + (isset($report['thinnest_mm']) ? ['thinnest_mm' => (float) $report['thinnest_mm']] : []) + ($now['lowpoly'] ? ['lowpoly' => true] : []) + ($glbFit ? ['glb' => $glbFit] : [])
                // a piece of a trophy series in the colour of its placing (TrophyColors; ModelPainter::auto reads it)
                + (($color = TrophyColors::known($pedestal['figure_color'] ?? null)) ? ['figure_color' => $color] : []),
        ]);
        ModelPainter::process($new, $report);

        return $new;
    }

    /** Current base of the file, or null when this file has none to change. */
    public function state(ModelFile $f): ?array
    {
        $req = $this->request($f);
        if (! $req || ! in_array($req->description['kind'] ?? null, ['bust', 'figure'], true)) {
            return null;
        }
        $own = is_array($f->tool_params) ? $f->tool_params : [];

        return [
            'type' => $own['pedestal'] ?? $req->description['pedestal'] ?? 'round',
            'name' => $own['name'] ?? $req->description['pedestal_name'] ?? '',
            'dedication' => $own['dedication'] ?? $req->description['pedestal_dedication'] ?? '',
            // the lettering of the other sides of a trophy's base (TrophyMaker::SIDES), as it was made
            'sides' => (array) ($own['sides'] ?? []),
            // the placing of a series piece on the front of a trophy's base (docs/AX.md §18.2), as it was made
            'place' => (string) ($own['place'] ?? ''),
            // a piece (or the figure on the page) of a series whose front carries a placing somewhere: the series' taller base
            'series_placed' => ! empty($own['series_placed']),
            'sink' => (int) ($own['sink'] ?? 0),
            'tidy' => (bool) ($own['tidy'] ?? true),
            // only a bust made with the whole figure kept beside it (source_full.stl) can be cut again or tilted
            'cut_controls' => ($req->description['kind'] ?? null) === 'bust' && is_file(dirname(Storage::disk(ModelFile::DISK)->path($f->storage_path)).'/source_full.stl'),
            'cut_shift' => (int) ($own['cut_shift'] ?? 0),
            'pitch' => (int) ($own['pitch'] ?? 0),
        ] + $this->heightState($req, $f, false, (string) ($own['pedestal'] ?? $req->description['pedestal'] ?? 'round')) + $this->lookState($req, $f);
    }

    /**
     * @param  array{type: string, name?: ?string, dedication?: ?string}  $pedestal
     *
     * @throws \RuntimeException when the figure cannot be separated from its old base
     */
    public function change(ModelFile $f, array $pedestal, string $front = 'keep', int $sink = 0, bool $tidy = true, int $cutShift = 0, int $pitch = 0): ModelFile
    {
        $req = $this->request($f);
        if (! $req || ($now = $this->state($f)) === null) {
            throw new \InvalidArgumentException('not a generated figure');
        }
        $trophy = ! empty($req->description['trophy']);
        $high = $this->askedHeight($pedestal['pedestal_h'] ?? null, false, (string) $pedestal['type'], (float) ($req->target_mm ?: config('ai.default_target_mm', 80)));
        // the placing of a series piece on the front (docs/AX.md §18.2): only a trophy's lettered base carries it
        $place = $trophy && self::lined((string) $pedestal['type'], $trophy) ? mb_substr(trim((string) ($pedestal['place'] ?? '')), 0, 24) : '';
        $three = $place !== '' && trim((string) ($pedestal['name'] ?? '')) !== '' && trim((string) ($pedestal['dedication'] ?? '')) !== '';
        // a series with such a piece: every piece and the figure on the page stand on that taller base (the owner, 6 Dec 2026)
        $series = $trophy && self::lined((string) $pedestal['type'], $trophy) && filter_var($pedestal['series_placed'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($high !== null && $trophy && in_array($pedestal['type'], self::TROPHY_LINED, true)) {
            $high = max(TrophyMaker::minHeight((string) $pedestal['type'], $three || $series), $high);        // a plinth with lines, as low as it has room for them
        } elseif ($series || ($three && $trophy && in_array($pedestal['type'], self::TROPHY_LINED, true))) {
            // the automatic height is far lower than three lines need: the base is as tall as they need (said here, not left to the
            // engine: its unit is an estimate on a figure from a photo, the height asked of it is exact)
            $high = TrophyMaker::minHeight((string) $pedestal['type'], true);
        }
        $disk = Storage::disk(ModelFile::DISK);
        $uuid = (string) Str::uuid();
        $rel = 'files/'.$uuid.'/original.stl';
        $abs = $disk->path($rel);
        File::ensureDirectoryExists(dirname($abs));
        $newSource = dirname($abs).'/source.stl';

        $oldSource = dirname($disk->path($f->storage_path)).'/source.stl';
        $hasSource = is_file($oldSource);
        // another height of the cut or a tilt starts from the whole figure, not from the already cut one
        $fullSource = dirname($disk->path($f->storage_path)).'/source_full.stl';
        $recut = $cutShift !== 0 || $pitch !== 0;
        if ($recut && ! ($this->state($f)['cut_controls'] ?? false)) {
            throw new \InvalidArgumentException('cut_unavailable');
        }
        $newFull = dirname($abs).'/source_full.stl';
        // the whole figure stays beside every new file of a bust that has it, so the next change can move the cut again
        $keepFull = is_file($fullSource);
        $plaque = self::lined((string) $pedestal['type'], $trophy);
        $named = $plaque || in_array($pedestal['type'], self::NAMED, true);
        // the other sides of a trophy's base (docs/AX.md §16): only a figure made for a trophy has them
        $sides = $trophy && $plaque ? TrophyMaker::cleanSides($pedestal['sides'] ?? null, (string) $pedestal['type']) : [];
        $extras = array_filter([
            'pedestal' => $pedestal['type'],
            'name' => $named ? ($pedestal['name'] ?? null) : null,
            'dedication' => $plaque ? ($pedestal['dedication'] ?? null) : null,
            'sides' => $sides ?: null,
            'place' => $place !== '' ? $place : null,
            'front' => $front,
            'sink' => $sink > 0 ? $sink / 100 : null,
            'tidy' => $tidy ?: null,
            // a whole figure stands on its lowest feet, as when it was made (GenerateModel, mesh_tool.feet_seat)
            'seat' => ($req->description['kind'] ?? null) === 'figure' ? 'feet' : null,
            'source_out' => $newSource,
            'cut' => $keepFull ? 'bust' : null,
            // the size is the bust's height, whatever base it stands on (GenerateModel)
            'height' => true,
            'cut_shift' => $cutShift !== 0 ? $cutShift / 100 : null,
            'pitch' => $pitch !== 0 ? $pitch : null,
            'ped_h' => $high,
            // a figure made for a trophy: the plinth holds its whole footprint, the square one is a plinth with the lines
            'trophy' => $trophy ?: null,
            // a wider plaque for a longer name (the trophy series, docs/AX.md)
            'plaque_w' => $plaque && is_numeric($pedestal['plaque_w'] ?? null) ? (float) $pedestal['plaque_w'] : null,
            // a faceted figure stays faceted when it is cut again from the whole one (a source kept without it is faceted already)
            'style' => $now['lowpoly'] ? 'lowpoly' : null, 'faces' => $now['lowpoly'] ? $now['faces'] : null,
            'full_out' => $keepFull ? $newFull : null,
            // files made before the source was kept: take the old base away first
            'strip_pedestal' => ! $hasSource,
            // every triangle's part: printed in colours without painting (ModelPainter::auto)
            'parts' => config('engines.paint.auto', true) ? true : null,
        ]);
        $target = (float) ($req->target_mm ?: config('ai.default_target_mm', 80));
        // which matrix of the parent leads from the GLB to the file this change starts from
        $inputKey = $keepFull ? 'to_full' : ($hasSource ? 'to_source' : 'matrix');
        try {
            $this->normalizer->toPrintableStl($keepFull ? $fullSource : ($hasSource ? $oldSource : $disk->path($f->storage_path)), $abs, $target, false, ['pedestal', 'solid'], $extras);
        } catch (\Throwable $e) {
            File::deleteDirectory(dirname($abs));
            throw new \RuntimeException('pedestal_failed', 0, $e);
        }
        if (! is_file($abs) || ! is_file($newSource)) {
            File::deleteDirectory(dirname($abs));
            throw new \RuntimeException('pedestal_failed');
        }
        $glbFit = $this->normalizer->glbFitFrom($this->glbOf($f), $inputKey);
        $report = $this->normalizer->report;
        if (($refused = TrophySideRefused::from($report)) !== null) {
            // a line too long for the real width of its side: nothing is made, the page names the side
            File::deleteDirectory(dirname($abs));
            throw $refused;
        }

        $new = ModelFile::create([
            'uuid' => $uuid, 'owner_user_id' => $f->owner_user_id, 'anonymous_session_id' => $f->anonymous_session_id,
            'original_name' => $f->original_name, 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => filesize($abs), 'sha256' => hash_file('sha256', $abs),
            'storage_path' => $rel, 'origin' => 'generated', 'origin_ref' => $f->origin_ref, 'status' => ModelFile::STATUS_UPLOADED,
            'tool_params' => ['pedestal' => $pedestal['type'], 'name' => $named ? (string) ($pedestal['name'] ?? '') : '', 'dedication' => $plaque ? (string) ($pedestal['dedication'] ?? '') : '', 'sink' => $sink, 'tidy' => $tidy, 'cut_shift' => $cutShift, 'pitch' => $pitch, 'pedestal_h' => $high] + ($sides ? ['sides' => $sides] : []) + ($place !== '' ? ['place' => $place] : []) + ($series ? ['series_placed' => true] : []) + $this->measured($report) + (! empty($report['sides']) ? ['text_sides' => $report['sides']] : []) + ($now['lowpoly'] ? ['lowpoly' => true] : []) + ($glbFit ? ['glb' => $glbFit] : [])
                // a trophy in the colour of its placing (TrophyColors; ModelPainter::auto reads it)
                + (($color = TrophyColors::known($pedestal['figure_color'] ?? null)) ? ['figure_color' => $color] : []),
        ]);
        ModelPainter::process($new, $report);

        return $new;
    }

    /** The height asked for, kept inside what this base can be; null = the automatic one. */
    private function askedHeight(mixed $value, bool $pet, string $type, float $target): ?float
    {
        $range = self::heightRange($pet, $type, $target);
        if ($range === null || ! is_numeric($value) || (float) $value <= 0) {
            return null;
        }

        return round(min((float) self::HEIGHT_MAX, max($range['min'], (float) $value)), 1);
    }

    /** What the normaliser measured and the file's page needs later: the height of the base as made, the triangles of a faceted figure. */
    private function measured(array $report): array
    {
        return array_intersect_key($report, array_flip(['pedestal_h_mm', 'pedestal_auto_mm', 'lowpoly_faces', 'lowpoly_error', 'base_grown_for_stability', 'overlap_mm', 'contact_mm2']));
    }

    /** The record of where the coloured GLB lies over this file (tool_params.glb), if it was measured. */
    private function glbOf(ModelFile $f): ?array
    {
        $g = is_array($f->tool_params) ? ($f->tool_params['glb'] ?? null) : null;

        return is_array($g) ? $g : null;
    }

    private function request(ModelFile $f): ?GenerationRequest
    {
        return $f->origin === 'generated' && $f->origin_ref ? GenerationRequest::where('token', $f->origin_ref)->first() : null;
    }
}
