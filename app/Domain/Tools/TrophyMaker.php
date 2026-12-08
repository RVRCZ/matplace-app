<?php

namespace App\Domain\Tools;

use App\Domain\Generation\ModelNormalizer;
use App\Domain\Generation\PedestalChanger;
use App\Engines\Translate\Translator;
use App\Models\GenerationRequest;
use App\Models\ModelFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A trophy from a figure that was not generated from a photo here (/tools/trophy, docs/AX.md): one of our ready-made figures
 * (TrophyGallery) or the customer's own model. The figure is closed and set to its height, a base with a name goes under it
 * (the same engine path as a generated figure: mesh_tool.py normalize with a pedestal), and its parts are told for the colours
 * (gold figure, black base, gold name: ModelPainter::auto). No generator is called. The closed figure stays beside the file
 * (source.stl) so another base, another name or another height is a few seconds of geometry (remake).
 */
final class TrophyMaker
{
    public const ORIGIN_REF = 'trophy';

    /** Bases of a figure that is not an animal; the page offers them in this order, the square plinth first (most trophies stand on one: the owner, 3 Dec 2026). */
    public const TYPES = ['square', 'plaque', 'round', 'round_plate', 'hexagon', 'column', 'none'];

    /**
     * The bases the trophy page shows (docs/AX.md §12): under a trophy the plaque is the square plinth with the same two lines (the owner,
     * 3 Dec 2026: "hranatý s nápisem a s cedulkou mi přijdou stejné"), so it has no button of its own. The key stays accepted everywhere
     * (TYPES): files, links and series made with it keep their shape.
     */
    public const OFFERED = ['square', 'round', 'round_plate', 'hexagon', 'column', 'none'];

    /** The base a trophy starts with. */
    public const DEFAULT_TYPE = 'square';

    /**
     * The style a trophy starts with: smooth (the owner, 6 Dec 2026: "udělej výchozí hladký styl"; until then the faceted one). A request that
     * names no style gets it; the faceted style stays one click away ("Hranatý", `style: lowpoly`).
     */
    public const DEFAULT_STYLE = 'smooth';

    /** Triangles of the faceted style a trophy starts with: the same as on the pet and figure pages (the owner, 3 Dec 2026: 2500 everywhere). */
    public const FACES_DEFAULT = PedestalChanger::FACES_DEFAULT;

    /**
     * Bases that carry the two lines: every one but "none" (the owner, 3 Dec 2026: "nápisy by měly být možné na všech podstavcích").
     * Under a trophy the square one is a plinth like the plaque, the round one a cylinder with the lines wrapped round its front, the
     * round one with a plate has them on a flat plate proud of the cylinder, the hexagon on its front face and the column wrapped
     * round its shaft (mesh_tool.trophy_plinth, lettered_plinth; docs/AX.md §12).
     */
    public const NAMED = ['square', 'plaque', 'round', 'round_plate', 'hexagon', 'column'];

    /**
     * The other sides of each base that may carry two lines of their own (docs/AX.md §16; mesh_tool.TROPHY_SIDES says the same): the
     * square plinth has a back, a left and a right face (left and right as the viewer of the front sees them), a round base, the
     * hexagon and the column a back only (the lines wrapped round the back of the wall, or on the hexagon's back face).
     */
    public const SIDES = ['square' => ['back', 'left', 'right'], 'plaque' => ['back', 'left', 'right'], 'round' => ['back'], 'round_plate' => ['back'], 'hexagon' => ['back'], 'column' => ['back']];

    /** The height of the base a trophy starts with (mm); 0 from the page = the automatic one. */
    public const DEFAULT_PEDESTAL_MM = 30.0;

    /** A plinth lower than this has no room for a line. */
    public const NAMED_MIN_MM = 8.0;

    /** Bases that need more height for two lines of 3 mm capitals (mesh_tool.TROPHY_MIN_H): the plate, the face of the hexagon, the shaft of the column. */
    public const MIN_HEIGHT = ['round_plate' => 14.0, 'hexagon' => 14.0, 'column' => 22.0];

    /**
     * The least height (mm) of a base whose front carries a placing over the name and the second line (docs/AX.md §18.2; the owner,
     * 6 Dec 2026: the name stays big): the placing at 8 mm capitals, the name at 7, the second line at 5 (mesh_tool.FRONT3_MIN_H and
     * FRONT3_BANDS say the same; a narrow face narrows a long line as it always did). The base grows to it, a taller one keeps its
     * height; a series with such a piece gives every piece and the trophy on the page this height (`series_placed`).
     */
    public const MIN_HEIGHT_PLACED = ['square' => 44.0, 'plaque' => 44.0, 'round' => 44.0, 'round_plate' => 42.0, 'hexagon' => 43.0, 'column' => 54.0];

    /**
     * What goes before the visitor's words when a figure is made from a description (docs/AX.md §8): a statuette for a trophy,
     * sculptural, in one solid piece, standing, with no base of its own (ours comes under it).
     */
    public const TEXT_PREFIX = 'Award trophy statuette, sculptural, cast in one solid piece, sturdy with thick parts, standing upright, no base, no plinth, no text: ';

    public const TEXT_MIN = 3;

    public const TEXT_MAX = 200;

    public const MIN_MM = 80;

    public const MAX_MM = 200;

    public const DEFAULT_MM = 120;

    public function __construct(private readonly ModelNormalizer $normalizer) {}

    /** The least height (mm) of this base when it carries the lines; `$three` = a placing over the name and the second line on its front. */
    public static function minHeight(string $type, bool $three = false): float
    {
        return $three ? (self::MIN_HEIGHT_PLACED[$type] ?? self::NAMED_MIN_MM) : (self::MIN_HEIGHT[$type] ?? self::NAMED_MIN_MM);
    }

    /**
     * The lettering of the other sides cleaned to what the engine takes: {side: [first line, second line]} of the sides this base has,
     * the lines cut like the front's (24 and 40 characters), a side with no line left out. Nothing asked = an empty array.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function cleanSides(mixed $sides, string $type): array
    {
        $out = [];
        foreach (self::SIDES[$type] ?? [] as $side) {
            $lines = array_values((array) (is_array($sides) ? ($sides[$side] ?? []) : []));
            $one = [mb_substr(trim((string) ($lines[0] ?? '')), 0, 24), mb_substr(trim((string) ($lines[1] ?? '')), 0, 40)];
            if ($one[0] !== '' || $one[1] !== '') {
                $out[$side] = $one;
            }
        }

        return $out;
    }

    /** The customer's wishes cleaned to what the engine takes. */
    public static function clean(array $o): array
    {
        $type = in_array($o['pedestal'] ?? null, self::TYPES, true) ? (string) $o['pedestal'] : self::DEFAULT_TYPE;
        $named = in_array($type, self::NAMED, true);
        $target = (float) max(self::MIN_MM, min(self::MAX_MM, is_numeric($o['target_mm'] ?? null) ? (float) $o['target_mm'] : self::DEFAULT_MM));
        $range = PedestalChanger::heightRange(false, $type, $target);
        // no word about the height = the trophy's own 30 mm; a word that is nothing or 0 (the slider at "auto", a trophy made so) = the automatic one
        $asked = array_key_exists('pedestal_h', $o) ? $o['pedestal_h'] : self::DEFAULT_PEDESTAL_MM;
        // the placing of a series piece on the front (docs/AX.md §18.2): the big first line over the name and the second line
        $place = $named ? mb_substr(trim((string) ($o['place'] ?? '')), 0, 24) : '';
        $three = $place !== '' && trim((string) ($o['name'] ?? '')) !== '' && trim((string) ($o['dedication'] ?? '')) !== '';
        // a series with such a piece: every piece and the trophy on the page stand on that taller base (the owner, 6 Dec 2026)
        $series = $named && filter_var($o['series_placed'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $high = null;
        if ($range !== null && is_numeric($asked) && (float) $asked > 0) {
            $high = round(min((float) PedestalChanger::HEIGHT_MAX, max($named ? self::minHeight($type, $three || $series) : $range['min'], (float) $asked)), 1);
        } elseif ($range !== null && ($three || $series)) {
            // the automatic height is far lower than three lines need: the base is as tall as they need
            $high = self::minHeight($type, true);
        }
        $lowpoly = ($o['style'] ?? self::DEFAULT_STYLE) === 'lowpoly';

        return [
            'pedestal' => $type, 'target_mm' => $target, 'pedestal_h' => $high,
            'name' => $named ? mb_substr(trim((string) ($o['name'] ?? '')), 0, 24) : '',
            'dedication' => $named ? mb_substr(trim((string) ($o['dedication'] ?? '')), 0, 40) : '',
            // a wider face for a longer name or a series (TrophySeries::plan); nothing = what the figure's footprint gives
            'plaque_w' => $named && is_numeric($o['plaque_w'] ?? null) && (float) $o['plaque_w'] > 0 ? round(min(TrophySeries::faceMax($type), max(30.0, (float) $o['plaque_w'])), 1) : null,
            'style' => $lowpoly ? 'lowpoly' : 'smooth',
            'faces' => $lowpoly ? max(PedestalChanger::FACES_MIN, min(PedestalChanger::FACES_MAX, (int) ($o['faces'] ?? self::FACES_DEFAULT))) : null,
            // the lettering of the other sides; a trophy without it keeps the params it always had (no key at all)
        ] + (($sides = self::cleanSides($o['sides'] ?? null, $type)) ? ['sides' => $sides] : [])
            // the placing on the front; a trophy without it keeps the params it always had (no key at all)
            + ($place !== '' ? ['place' => $place] : [])
            // a piece of a series whose front carries a placing somewhere: the series' taller base; without it no key at all
            + ($series ? ['series_placed' => true] : [])
            // the colour of the figure and the lettering by a placing (TrophyColors); a trophy without it keeps the params and the colours it always had
            + (($color = TrophyColors::known($o['figure_color'] ?? null)) ? ['figure_color' => $color] : []);
    }

    /** @param  array{owner_user_id: ?int, anonymous_session_id: ?int}  $owner */
    public function fromGallery(string $key, array $owner, array $options): ModelFile
    {
        $stl = TrophyGallery::stlPath($key) ?? throw new \InvalidArgumentException('unknown figure');

        return $this->build($stl, $owner, $options, ['figure' => $key]);
    }

    /** The customer's own model (an upload already normalised to an STL by the upload pipeline). */
    public function fromFile(ModelFile $upload, array $options): ModelFile
    {
        $stl = $upload->absoluteStlPath();
        if (! $stl || ! is_file($stl)) {
            throw new \RuntimeException('trophy_failed');
        }

        return $this->build($stl, ['owner_user_id' => $upload->owner_user_id, 'anonymous_session_id' => $upload->anonymous_session_id], $options, ['figure' => 'upload', 'upload' => $upload->uuid]);
    }

    /** The visitor's words as the generator gets them: the trophy statuette first, then what it is to be. */
    public static function textPrompt(string $words): string
    {
        return self::TEXT_PREFIX.mb_substr(trim((string) preg_replace('/\s+/u', ' ', $words)), 0, self::TEXT_MAX);
    }

    /**
     * The visitor's words in English for the generator (the owner, 3 Dec 2026: "hokejista s holí" went to it as it was typed): the
     * app's own translator (App\Engines\Translate\Translator, the one of the catalogue and the colours) says what language they
     * are in and gives them in English; words already in English come back as they are. Without the translator, or when it
     * fails, the words go on as typed: a figure is still made.
     */
    public static function english(string $words): string
    {
        $words = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $words)), 0, self::TEXT_MAX);
        try {
            $translator = app(Translator::class);
            if ($words === '' || ! $translator->available()) {
                return $words;
            }
            $english = trim((string) ($translator->translate($words, ['en'], null, Translator::STYLE_FAITHFUL, ['kind' => 'trophy_prompt'])->texts['en'] ?? ''));

            return $english !== '' ? mb_substr((string) preg_replace('/\s+/u', ' ', $english), 0, self::TEXT_MAX) : $words;
        } catch (\Throwable $e) {
            Log::warning('The description of a trophy figure was not translated, it goes to the generator as typed', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return $words;
        }
    }

    /** Whether this generation is a figure made from a description on the trophy page. */
    public static function isTextFigure(GenerationRequest $g): bool
    {
        return $g->type === 'text' && str_starts_with((string) $g->prompt, self::TEXT_PREFIX);
    }

    /**
     * A figure made from a description (a text generation with the trophy prefix): its model gets a base like the customer's own model.
     * The same words give the same model to everyone (GenerationService::reuseOrDispatch), so the trophy is the asking visitor's, whoever
     * the generated file belongs to.
     *
     * @param  array{owner_user_id: ?int, anonymous_session_id: ?int}  $owner
     */
    public function fromGeneration(GenerationRequest $g, array $owner, array $options): ModelFile
    {
        $model = $g->status === 'done' ? $g->resultFile : null;
        $stl = $model?->absoluteStlPath();
        if (! self::isTextFigure($g) || ! $stl || ! is_file($stl)) {
            throw new \RuntimeException('trophy_failed');
        }

        // the words as the visitor typed them stay with the trophy (the generator got them in English)
        return $this->build($stl, $owner, $options, ['figure' => 'text', 'generation' => $g->token] + array_filter(['words' => $g->description['trophy_words'] ?? null]));
    }

    /** Whether this file is a trophy made here (it has its closed figure beside it). */
    public static function isMade(?ModelFile $f): bool
    {
        return $f !== null && $f->origin === 'tool' && $f->origin_ref === self::ORIGIN_REF && is_array($f->tool_params['trophy'] ?? null);
    }

    /** What the file was made with (the options as cleaned) and where the figure came from. */
    public static function state(ModelFile $f): array
    {
        return (array) ($f->tool_params['trophy'] ?? []);
    }

    /** Another base, name or height for a trophy made here: from the figure kept beside it, no new upload needed. */
    public function remake(ModelFile $f, array $options): ModelFile
    {
        if (! self::isMade($f)) {
            throw new \InvalidArgumentException('not a trophy');
        }
        $source = dirname(Storage::disk(ModelFile::DISK)->path($f->storage_path)).'/source.stl';
        if (! is_file($source)) {
            throw new \RuntimeException('trophy_failed');
        }
        $was = self::state($f);

        return $this->build($source, ['owner_user_id' => $f->owner_user_id, 'anonymous_session_id' => $f->anonymous_session_id], $options + ['target_mm' => $was['target_mm'] ?? self::DEFAULT_MM], array_intersect_key($was, array_flip(['figure', 'upload', 'generation', 'words', 'pits_checked'])));
    }

    private function build(string $sourceStl, array $owner, array $options, array $meta): ModelFile
    {
        $o = self::clean($options);
        $disk = Storage::disk(ModelFile::DISK);
        $uuid = (string) Str::uuid();
        $rel = 'files/'.$uuid.'/original.stl';
        $abs = $disk->path($rel);
        File::ensureDirectoryExists(dirname($abs));
        $newSource = dirname($abs).'/source.stl';
        try {
            $this->normalizer->toPrintableStl($sourceStl, $abs, $o['target_mm'], false, ['pedestal', 'solid'], array_filter([
                'pedestal' => $o['pedestal'], 'name' => $o['name'] ?: null, 'dedication' => $o['dedication'] ?: null, 'sides' => $o['sides'] ?? null, 'place' => $o['place'] ?? null,
                // the size is the height of the figure alone ("Výška figury"), the whole base comes under it: 120 mm on a 30 mm base is about
                // 150 mm in all, and the fixed price is the trophy band of 120 mm (StatuePrice::trophyFigure, docs/AX.md §9)
                'height' => true, 'figure_height' => true, 'ped_h' => $o['pedestal_h'], 'plaque_w' => $o['plaque_w'], 'source_out' => $newSource,
                // a trophy's plinth reaches beyond the figure's whole footprint (mesh_tool pedestal_mesh: a ball on a plaque a third its width hid it)
                'trophy' => true,
                // a whole statuette stands on its own bottom: nothing of it is sunk into the base (mesh_tool.bottom_seat; the round-2 figures
                // have feet and wheels that the seat of a generated chest swallowed)
                'seat' => 'bottom',
                'style' => $o['style'] === 'lowpoly' ? 'lowpoly' : null, 'faces' => $o['faces'],
                // small blind cavities (the finger holes of a bowling ball) are closed before the facets are made: the faceted style turns
                // each into a ragged notch that reads as a damaged print (F26-000240; engines/python/pit_tool.py, docs/AX.md §16)
                // the figure kept beside a trophy that went through the guard is already whole: another base or name does not look again;
                // the customer's own model is never changed (a hole in it may be meant)
                'pits' => empty($meta['pits_checked']) && ($meta['figure'] ?? null) !== 'upload' ? 'fill' : null,
                'parts' => config('engines.paint.auto', true) ? true : null,
            ]));
        } catch (\Throwable $e) {
            File::deleteDirectory(dirname($abs));
            throw new \RuntimeException('trophy_failed', 0, $e);
        }
        $report = $this->normalizer->report;
        if (! is_file($abs) || ! is_file($newSource)) {
            File::deleteDirectory(dirname($abs));
            throw new \RuntimeException('trophy_failed');
        }
        if (($refused = TrophySideRefused::from($report)) !== null) {
            // a line too long for the real width of its side: nothing is made, the page names the side
            File::deleteDirectory(dirname($abs));
            throw $refused;
        }
        $name = in_array($meta['figure'] ?? 'trophy', ['upload', 'text'], true) ? 'trophy' : (string) $meta['figure'];
        if (isset($report['pits_left']) && ! isset($report['pit_error'])) {
            $meta['pits_checked'] = true;
        }
        $measured = array_intersect_key($report, array_flip(['pedestal_h_mm', 'pedestal_auto_mm', 'lowpoly_faces', 'lowpoly_error', 'base_grown_for_stability', 'text_cap_mm', 'text_width_mm', 'face_width_mm', 'plinth_mm', 'text_wrapped',
            'pits', 'pits_filled', 'pits_left', 'dimples', 'pit_error']));
        if ((int) ($report['pits_left'] ?? 0) > 0 || isset($report['pit_error'])) {
            // the guard could not close every pit: the trophy is made as it is, the operator hears of it (the log level in production is warning)
            Log::warning('Trophy figure keeps pits in its surface', ['file' => $uuid] + $meta + array_intersect_key($report, array_flip(['pits', 'pits_filled', 'pits_left', 'pit_error', 'pit_depth'])));
        }
        $new = ModelFile::create([
            'uuid' => $uuid, 'owner_user_id' => $owner['owner_user_id'], 'anonymous_session_id' => $owner['anonymous_session_id'],
            'original_name' => $name.'.stl', 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => filesize($abs), 'sha256' => hash_file('sha256', $abs),
            'storage_path' => $rel, 'origin' => 'tool', 'origin_ref' => self::ORIGIN_REF, 'status' => ModelFile::STATUS_UPLOADED,
            'tool_params' => ['trophy' => $o + $meta, 'pedestal' => $o['pedestal'], 'name' => $o['name'], 'dedication' => $o['dedication'], 'pedestal_h' => $o['pedestal_h']]
                // the series' taller base (the page reads it beside the other params, as for a figure from a photo)
                + (! empty($o['series_placed']) ? ['series_placed' => true] : [])
                + $measured + (! empty($report['sides']) ? ['text_sides' => $report['sides']] : []) + ($o['style'] === 'lowpoly' ? ['lowpoly' => true] : [])
                + (isset($o['figure_color']) ? ['figure_color' => $o['figure_color']] : []),
        ]);
        ModelPainter::process($new, $report);

        return $new;
    }
}
