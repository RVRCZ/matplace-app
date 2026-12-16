<?php

namespace App\Domain\Tools;

use App\Domain\Farm\FarmGate;
use App\Domain\Farm\FarmRefusal;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\ProductPrice;
use App\Domain\Farm\StatuePrice;
use App\Domain\Farm\TrophySeriesPrice;
use App\Domain\Generation\PedestalChanger;
use App\Engines\Repair\PythonTool;
use App\Models\AnonymousSession;
use App\Models\FarmOrder;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;

/**
 * A series of trophies with names (/tools/trophy, docs/AX.md): the figure is made once, every name is a base of its own from the
 * same closed figure (no new generation). The page makes the pieces one by one (piece()), asks the price of the whole
 * (quote(): pieces × the fixed band of the figure, TrophySeriesPrice) and then opens ONE order for the whole series (order(),
 * docs/AX.md §19), or, when the farm has no band for the figure's size, sends the operator an inquiry (inquiry()).
 *
 * One piece = one model file with its coloured twin; every distinct line is a child order of the series' order once it is paid,
 * whose copies are the pieces with that line (App\Domain\Farm\TrophySeriesPrints). The files of a series share `trophy_series`
 * in their tool_params.
 *
 * A row may carry its placing and the colour of its figure (docs/AX.md §18; the owner, 5 Dec 2026): "Jan Novák; kapitán; 1. místo".
 * The placing is lettered in front by default (the owner, 6 Dec 2026): the big first line of the plaque, the row's name and second
 * line under it. On the back, the left or the right side it takes the place of that side's first line (a row without one keeps the
 * side as the series has it). The colour (TrophyColors: gold, silver, bronze) is a word of the row or follows the placing. Pieces in
 * other colours are still bases of the one figure: nothing is generated again.
 */
final class TrophySeries
{
    public const MAX_PIECES = 50;

    /** The smallest capital height a line is set in (pet_kind.MIN_CAP): under it the lettering is a smudge. */
    public const MIN_CAP_MM = 3.0;

    /** The capital height a line is set in when the plaque has room: the plaque grows for it up to the widest face below. */
    public const PREFERRED_CAP_MM = 4.0;

    /** The widest face of a plaque (mm): the longest side of a trophy base that still sits on the bed with its figure. */
    public const FACE_MAX_MM = 130.0;

    /**
     * Bases whose face cannot be that wide (docs/AX.md §12; mesh_tool.TROPHY_FACE_MAX says the same): the flat plate is a chord of a round
     * plinth (0.7 of a diameter of 130 mm), the face of a hexagon is one of its sides (half of 130 mm across the corners).
     */
    public const FACE_MAX = ['round_plate' => 91.0, 'hexagon' => 65.0];

    /** The face a base has by itself, as a share of the figure's height (an estimate: the least side is a quarter of the height). */
    private const FACE_SHARE = ['round_plate' => 0.175, 'hexagon' => 0.144];

    /**
     * Bases that grow only as far as the least capital height needs: a hexagon is twice as wide as its face, 4 mm capitals of a
     * long line would make it a table under the figure.
     */
    private const GROWS_FOR_LEAST = ['hexagon'];

    /** The widest face of this base (mm). */
    public static function faceMax(?string $type): float
    {
        return self::FACE_MAX[$type] ?? self::FACE_MAX_MM;
    }

    /** The share of the face the lettering may fill (mesh_tool: a line wider than this is scaled down to it). */
    public const FACE_FILL = 0.86;

    public function __construct(private readonly TrophyMaker $maker, private readonly PedestalChanger $changer, private readonly OrderService $orders, private readonly OrderFlow $flow, private readonly PythonTool $python) {}

    /**
     * The lines of the textarea as pieces. "Jan Novák; Hráč sezóny" is a name and a second line; an empty line is dropped. No
     * line at all = `$count` pieces of the figure as it stands (name null = the file's own).
     *
     * A third field is the placing of the piece ("Jan Novák; kapitán; 1. místo"), a last field that is the word of a colour
     * ("…; 1. místo; zlatá", or "Jan Novák; kapitán; stříbrná" with no placing) the colour of its figure. A row of one or two
     * fields is what it always was: it has no `place` and no `color` key at all.
     *
     * @return list<array{name: ?string, dedication: ?string, place?: string, color?: string}>
     */
    public static function parse(string $text, int $count = 1): array
    {
        $rows = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $fields = array_map('trim', explode(';', $line));
            $more = array_slice($fields, 2);
            $color = $more ? TrophyColors::fromWord((string) end($more)) : null;
            if ($color !== null) {
                array_pop($more);
            }
            $place = trim(implode('; ', array_filter($more, fn (string $f) => $f !== '')));
            $rows[] = ['name' => $fields[0], 'dedication' => $fields[1] ?? ''] + ($place !== '' ? ['place' => $place] : []) + ($color !== null ? ['color' => $color] : []);
        }

        return $rows ?: array_fill(0, max(1, $count), ['name' => null, 'dedication' => null]);
    }

    /**
     * The colour of a row's figure: the one its word names, else (with "colours by placing" on) the one of its placing; null = the
     * colours a trophy always had.
     *
     * @param  array{place?: ?string, color?: ?string}  $row
     */
    public static function colorOf(array $row, bool $byPlace = true): ?string
    {
        return TrophyColors::known($row['color'] ?? null) ?? ($byPlace ? TrophyColors::fromPlace((string) ($row['place'] ?? '')) : null);
    }

    /** The sides a placing may be lettered on: the front first (the default), then the other sides of the base. */
    public const PLACE_SIDES = ['front', 'back', 'left', 'right'];

    /** The side a placing goes to when none is said. */
    public const DEFAULT_PLACE_SIDE = 'front';

    /** Whether this base can carry a placing on that side: the front of every base with lines, the other sides it has (TrophyMaker::SIDES). */
    public static function placeSideOk(?string $side, ?string $type): bool
    {
        $type ??= TrophyMaker::DEFAULT_TYPE;

        return $side === 'front' ? in_array($type, TrophyMaker::NAMED, true) : in_array($side, TrophyMaker::SIDES[$type] ?? [], true);
    }

    /**
     * The other sides of one piece: the series' own with the placing of the piece as the first line of the chosen side (the second
     * line of that side stays the series'). A base without that side, a piece without a placing, or a placing in front keeps the sides
     * as they are.
     *
     * @param  array<string, array{0: string, 1: string}>  $sides
     * @return array<string, array{0: string, 1: string}>
     */
    public static function sidesWith(array $sides, ?string $place, ?string $side, ?string $type): array
    {
        $place = trim((string) $place);
        if ($place === '' || $side === 'front' || ! in_array($side, TrophyMaker::SIDES[$type ?? TrophyMaker::DEFAULT_TYPE] ?? [], true)) {
            return $sides;
        }

        return [$side => [$place, (string) ($sides[$side][1] ?? '')]] + $sides;
    }

    /**
     * The width in mm of every line set in the font of the models (engines/python/text_fit.py, the same outlines the base is made of) at a
     * capital height; cached by text. Without Python an estimate by the number of characters (0.62 em, the cap is 0.7 em).
     *
     * @param  list<string>  $lines
     * @return list<float>
     */
    public function measure(array $lines, float $cap): array
    {
        $key = 'trophy:text:'.md5(json_encode([$lines, $cap]));
        $cached = Cache::get($key);
        if (is_array($cached) && count($cached) === count($lines)) {
            return $cached;
        }
        $widths = null;
        if ($this->python->available()) {
            $font = base_path('engines/fonts/Montserrat-wght.ttf');
            try {
                $r = $this->python->runScript('text_fit.py', [is_file($font) ? $font : base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf'), (string) $cap, json_encode($lines, JSON_UNESCAPED_UNICODE)], 30);
                $widths = ! empty($r['ok']) && count((array) $r['widths']) === count($lines) ? array_map('floatval', $r['widths']) : null;
            } catch (\Throwable) {
                $widths = null;
            }
        }
        $widths ??= array_map(fn (string $l) => round(mb_strlen($l) * 0.62 * $cap / 0.7, 2), $lines);
        Cache::put($key, $widths, 3600);

        return $widths;
    }

    /**
     * Whether every line fits a plaque and how wide the plaque has to be, by the real width of the text: a line is set at 4 mm capitals
     * when the plaque can grow for it, down to 3 mm at the widest face (130 mm); a line that is wider than that even at 3 mm, or longer than
     * the base takes at all (24 characters, 40 for the second line), does not fit. The default face is what the figure's footprint gives
     * (an estimate from the height: at least 0.378 x); the plaque only grows from it. `$type` is the base: the plate of the round plinth
     * and the face of the hexagon are narrower (faceMax), the hexagon grows only for 3 mm capitals.
     *
     * `$sides` is the lettering of the other sides (TrophyMaker::cleanSides, docs/AX.md §16), common to all the pieces. The back is as wide
     * as the front, so its lines are planned like a piece's and the base grows for them too. The left and the right face of a square plinth
     * are as deep as what stands on it needs: here only a line that no face could hold is refused (`sides.<side>.fits`); whether it fits the
     * real side is said when the trophy is made (TrophySideRefused), with the width of that side.
     *
     * A row's placing (`place`) goes to the side `$placeSide` of that piece. In front (the default) it is the big first line of the plaque
     * over the name and the second line: planned like a line of the front, the plaque grows for it (the base grows in height for the third
     * line in the engine, TrophyMaker::MIN_HEIGHT_PLACED). On the back it is that side's first line (sidesWith), planned the same way; on
     * the left or the right only what no face could hold is refused here, as for the series' own lettering there. `lines[i].place` says
     * how it fared; a base without that side letters no placing and checks none.
     *
     * @param  list<array{name: ?string, dedication: ?string, place?: ?string}>  $rows
     * @param  array<string, array{0: string, 1: string}>  $sides
     * @return array{face_mm: float, plaque_w: float, face_max_mm: float, fits: bool, lines: list<array{name: array{width_mm: float, fits: bool}, dedication: array{width_mm: float, fits: bool}, place?: array{width_mm: float, fits: bool}}>, sides: array<string, array{fits: bool, width_mm: list<float>}>}
     */
    public function plan(array $rows, float $targetMm, ?string $type = null, array $sides = [], ?string $placeSide = self::DEFAULT_PLACE_SIDE): array
    {
        $pieces = count($rows);
        $placeSide = self::placeSideOk($placeSide, $type) ? $placeSide : null;
        $places = $placeSide === null ? [] : array_filter(array_map(fn (array $r) => trim((string) ($r['place'] ?? '')), $rows), fn (string $p) => $p !== '');
        if ($placeSide === 'back') {
            // the back is as wide as the front: a placing there is one more line the base has to hold
            foreach ($places as $place) {
                $rows[] = ['name' => $place, 'dedication' => ''];
            }
        }
        if (isset($sides['back'])) {
            $rows[] = ['name' => $sides['back'][0], 'dedication' => $sides['back'][1]];
        }
        $face = round((self::FACE_SHARE[$type] ?? 2.1 * 0.18) * max(TrophyMaker::MIN_MM, min(TrophyMaker::MAX_MM, $targetMm)), 1);
        $faceMax = self::faceMax($type);
        $prefer = in_array($type, self::GROWS_FOR_LEAST, true) ? self::MIN_CAP_MM : self::PREFERRED_CAP_MM;
        $flat = [];
        foreach ($rows as $row) {
            $flat[] = (string) $row['name'];
            $flat[] = (string) $row['dedication'];
        }
        $at3 = $this->measure($flat, self::MIN_CAP_MM);
        $need = 0.0;
        $lines = [];
        $all = true;
        foreach ($rows as $i => $row) {
            $one = [];
            foreach ([['name', 24, $at3[2 * $i]], ['dedication', 40, $at3[2 * $i + 1]]] as [$k, $max, $w3]) {
                $fits = mb_strlen((string) $row[$k]) <= $max && $w3 <= self::FACE_FILL * $faceMax;
                $all = $all && $fits;
                // the face that would hold the line at the preferred capital height
                $need = max($need, $fits ? $w3 * $prefer / self::MIN_CAP_MM / self::FACE_FILL : 0.0);
                $one[$k] = ['width_mm' => round($w3, 1), 'fits' => $fits];
            }
            $lines[] = $one;
        }
        $about = [];
        if (isset($sides['back'])) {
            $back = $lines[$pieces + ($placeSide === 'back' ? count($places) : 0)];
            unset($lines[$pieces + ($placeSide === 'back' ? count($places) : 0)]);
            $lines = array_values($lines);
            $about['back'] = ['fits' => $back['name']['fits'] && $back['dedication']['fits'], 'width_mm' => [$back['name']['width_mm'], $back['dedication']['width_mm']]];
        }
        foreach (array_intersect_key($sides, ['left' => 1, 'right' => 1]) as $side => $two) {
            $w = $this->measure([(string) $two[0], (string) $two[1]], self::MIN_CAP_MM);
            $fits = mb_strlen((string) $two[0]) <= 24 && mb_strlen((string) $two[1]) <= 40 && max($w) <= self::FACE_FILL * $faceMax;
            $all = $all && $fits;
            $about[$side] = ['fits' => $fits, 'width_mm' => [round($w[0], 1), round($w[1], 1)]];
        }
        $placed = array_slice($lines, $pieces);
        $lines = array_slice($lines, 0, $pieces);
        if ($placeSide !== null && $places) {
            $w = $placeSide === 'back' ? [] : $this->measure(array_values($places), self::MIN_CAP_MM);
            foreach (array_keys($places) as $n => $i) {
                $one = $placeSide === 'back' ? $placed[$n]['name'] : ['width_mm' => round($w[$n], 1), 'fits' => mb_strlen($places[$i]) <= 24 && $w[$n] <= self::FACE_FILL * $faceMax];
                if ($placeSide === 'front' && $one['fits']) {
                    // in front the placing is one more line of the plaque: the plaque grows for it like for the name
                    $need = max($need, $w[$n] * $prefer / self::MIN_CAP_MM / self::FACE_FILL);
                }
                $all = $all && $one['fits'];
                $lines[$i]['place'] = $one;
            }
        }

        return ['face_mm' => $face, 'plaque_w' => round(min($faceMax, max($face, $need)), 1), 'face_max_mm' => $faceMax, 'fits' => $all, 'lines' => $lines, 'sides' => $about];
    }

    /**
     * The distinct lines with how many pieces carry each: [{name, dedication, place?, color?, copies}] in the order of first appearance.
     * Two rows are one piece only when their placing and their colour are the same too.
     */
    public static function groups(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $key = (string) $row['name']."\n".(string) $row['dedication']."\n".(string) ($row['place'] ?? '')."\n".(string) ($row['color'] ?? '');
            $out[$key] ??= $row + ['copies' => 0];
            $out[$key]['copies']++;
        }

        return array_values($out);
    }

    /** The file the order is made of: the coloured twin when the figure has one and it did not fail, else the file itself. */
    public static function printFile(ModelFile $f): ModelFile
    {
        return ModelPainter::twinOf($f) ?? $f;
    }

    /** The model a coloured twin was made over (a trophy's own file, or the generated figure). */
    public static function sourceOf(ModelFile $f): ModelFile
    {
        for ($hops = 0; $f->origin === 'paint' && $f->origin_ref && $hops < 5; $hops++) {
            $f = ModelFile::where('uuid', $f->origin_ref)->first() ?? $f;
            if ($f->origin !== 'paint') {
                break;
            }
        }

        return $f;
    }

    /**
     * One piece of a series: the base file with this name on its base (the figure of $base is not generated again). Always a file of its
     * own, even for the name the base has: the base is the preview of the page and must not become a piece of the series.
     *
     * `$place` is the placing of the piece: in front the big first line over the name and the second line, on another side `$side` the
     * first line of that side (sidesWith); `$color` the colour of its figure
     * and lettering (TrophyColors). A colour the farm has no spool for now is not given: the piece is in the colours a trophy always had
     * and says so (`trophy_piece.color_missing`).
     *
     * `$seriesPlaced` says that some piece of the series carries its placing in front over a name and a second line: every piece then
     * stands on that taller base (TrophyMaker::MIN_HEIGHT_PLACED; the owner, 6 Dec 2026: the whole series has one base height), a piece
     * without a placing too. Null = as the trophy on the page was made (the page makes it so before the pieces).
     *
     * @throws \RuntimeException the base could not be made
     */
    public function piece(ModelFile $base, string $token, ?string $name, ?string $dedication, ?float $plaqueW = null, ?string $place = null, ?string $side = null, ?string $color = null, ?bool $seriesPlaced = null): ModelFile
    {
        $base = self::sourceOf($base);
        $now = $this->namesOf($base);
        $color = TrophyColors::known($color);
        $given = $color !== null && TrophyColors::spool($color) !== null ? $color : null;
        $place = mb_substr(trim((string) $place), 0, 24);
        $piece = $this->make($base, $name ?? $now['name'], $dedication ?? $now['dedication'], $plaqueW, $place, $side, $given, $seriesPlaced);
        // A series has the preview's figure and base. Individual lettering does not change its quoted price.
        $reference = ProductPrice::enabled() ? app(ProductPrice::class)->forFile($base, 1) : null;
        $this->mark($piece, $token, $name ?? $now['name'], $dedication ?? $now['dedication'],
            ($reference ? ['series_unit_g' => $reference['unit_grams']] : []) +
            ($place !== '' ? ['place' => $place, 'place_side' => $side] : []) + ($given !== null ? ['color' => $given] : []) + ($color !== null && $given === null ? ['color_missing' => $color] : []));

        return $piece->refresh();
    }

    /** @return array{name: string, dedication: string} */
    private function namesOf(ModelFile $f): array
    {
        $own = (array) $f->tool_params;
        $state = TrophyMaker::isMade($f) ? null : ($this->changer->petState($f) ?? $this->changer->state($f));

        return ['name' => (string) ($state['name'] ?? $own['name'] ?? ''), 'dedication' => (string) ($state['dedication'] ?? $own['dedication'] ?? '')];
    }

    private function make(ModelFile $base, string $name, string $dedication, ?float $plaqueW = null, string $place = '', ?string $side = null, ?string $color = null, ?bool $seriesPlaced = null): ModelFile
    {
        if (TrophyMaker::isMade($base)) {
            $was = TrophyMaker::state($base);

            // the colour is the piece's own, never the one of the trophy on the page: no colour = the colours a trophy always had
            // the placing is the piece's own too: in front, or none (never the one of the trophy on the page)
            // the height is the series' own: the taller base of a series with three lines in front on every piece (the trophy's pedestal_h else)
            return $this->maker->remake($base, ['name' => $name, 'dedication' => $dedication, 'plaque_w' => $plaqueW, 'figure_color' => $color, 'place' => $side === 'front' ? $place : null,
                'series_placed' => $seriesPlaced ?? ! empty($was['series_placed']),
                'sides' => self::sidesWith((array) ($was['sides'] ?? []), $place, $side, $was['pedestal'] ?? null)] + $was);
        }
        $own = (array) $base->tool_params;
        if (($pet = $this->changer->petState($base)) !== null) {
            // an animal's base has no other sides: its placing is only its colour
            return $this->changer->changePet($base, ['type' => $pet['type'], 'name' => $name, 'dedication' => $dedication, 'name_side' => $pet['name_side'], 'pedestal_h' => $pet['pedestal_h'], 'figure_color' => $color]);
        }
        $fig = $this->changer->state($base);
        if ($fig === null) {
            throw new \InvalidArgumentException('not a figure');
        }

        // the other sides are the series' own: every piece carries what the figure on the page has there (docs/AX.md §16), but for its placing
        return $this->changer->change($base, ['type' => $fig['type'], 'name' => $name, 'dedication' => $dedication, 'sides' => self::sidesWith((array) ($fig['sides'] ?? []), $place, $side, $fig['type']), 'place' => $side === 'front' ? $place : null, 'series_placed' => $seriesPlaced ?? $fig['series_placed'], 'pedestal_h' => $fig['pedestal_h'], 'plaque_w' => $plaqueW, 'figure_color' => $color], 'keep', (int) $fig['sink'], (bool) $fig['tidy'], (int) ($own['cut_shift'] ?? 0), (int) ($own['pitch'] ?? 0));
    }

    /** The piece and its coloured twin carry the token of the series: from then on they are priced as a piece of a series (TrophySeriesPrice), not by the statue price of the size. */
    private function mark(ModelFile $piece, string $token, string $name, string $dedication, array $more = []): void
    {
        foreach (array_filter([$piece, ModelPainter::twinOf($piece)]) as $f) {
            $f->forceFill(['tool_params' => (array) $f->tool_params + ['trophy_series' => $token, 'trophy_piece' => ['name' => $name, 'dedication' => $dedication] + $more]])->save();
        }
    }

    /** A piece as a line of the order's note and of the inquiry: "Jan Novák; kapitán; 1. místo". */
    private static function line(array $item): string
    {
        return implode('; ', array_filter([(string) $item['name'], (string) $item['dedication'], (string) ($item['place'] ?? '')], fn (string $s) => $s !== ''));
    }

    /**
     * The total uses the preview model for all pieces. Height bands remain available for the legacy tariff.
     *
     * @param  list<int>  $copies  the pieces of each distinct line
     * @return array{count: int, total: float, unit: ?float, size_mm: ?float, band_mm: ?float, inquiry: bool, currency: string}|null null when the farm cannot name a price
     */
    public function quote(ModelFile $file, array $copies, ?User $user, ?AnonymousSession $session, ?string $material = null): ?array
    {
        $count = array_sum($copies);
        // the coloured twin is made in the queue: seconds after the trophy it is not ready yet and the page asked for the price at
        // once and got none ("Cenu teď nejde určit", the owner 3 Dec 2026). The same shape without its colours gives the same price.
        $twin = self::printFile($file);
        $file = $twin->isReady() ? $twin : $file;
        if ($count < 1) {
            return null;
        }
        if (ProductPrice::enabled() && FarmGate::open($user) && ($user || $session?->id) && $file->isReady()) {
            $pricing = app(ProductPrice::class);
            $product = $pricing->forFile($file, $count, 1, $count > 1);
            if ($product) {
                return ['count' => $count, 'total' => $product['total'], 'unit' => $product['unit'], 'size_mm' => $product['size_mm'],
                    'band_mm' => null, 'inquiry' => false, 'currency' => Money::CZK,
                    'single' => ProductPrice::total($product['unit_grams']), 'three' => ProductPrice::total(3 * $product['unit_grams'])];
            }
        }
        if ($count === 1) {
            $q = $this->orders->quoteForFile($file, $user, $session, 1, $material);

            return $q ? ['count' => 1, 'total' => (float) $q['total'], 'unit' => (float) $q['total'], 'size_mm' => null, 'band_mm' => null, 'inquiry' => false, 'currency' => $q['currency']] : null;
        }
        if (! FarmGate::open($user) || (! $user && ! $session?->id)) {
            return null;
        }
        $band = app(TrophySeriesPrice::class)->forFile($file, $count);
        if ($band === null) {
            // no band for this size: the series is priced by hand (the inquiry of the page)
            return ['count' => $count, 'total' => 0.0, 'unit' => null, 'size_mm' => app(StatuePrice::class)->trophyFigure($file), 'band_mm' => null, 'inquiry' => true, 'currency' => Money::CZK];
        }

        return ['count' => $count, 'total' => (float) $band['total'], 'unit' => (float) $band['unit'], 'size_mm' => (float) $band['size_mm'], 'band_mm' => (float) $band['band_mm'], 'inquiry' => false, 'currency' => Money::CZK];
    }

    /**
     * The series as ONE order (docs/AX.md §19, "jak mapy"): one price (pieces × the band), one payment, one delivery. Its file is the first
     * piece (the order page shows it); `series` lists every distinct line with its piece's file, copies, placing and colour. When it is paid
     * every line becomes a child order printed in its own colours (TrophySeriesPrints). The daily limit counts it once.
     *
     * The order's first colour is the one of the first piece's figure (the order page names it; the pieces keep their own).
     *
     * @param  list<array{file: ModelFile, copies: int, name: string, dedication: string, place?: string, color?: ?string}>  $items
     *
     * @throws FarmRefusal
     */
    public function order(array $items, string $token, ?User $user, ?AnonymousSession $session, ?string $material = null): FarmOrder
    {
        $total = array_sum(array_column($items, 'copies'));
        $rows = [];
        foreach ($items as $item) {
            $print = self::printFile($item['file']);
            $rows[] = ['file' => $print->uuid, 'copies' => (int) $item['copies'], 'name' => (string) $item['name'], 'dedication' => (string) $item['dedication'],
                'place' => (string) ($item['place'] ?? ''), 'color' => TrophyColors::known($item['color'] ?? null)];
        }
        $first = self::printFile($items[0]['file']);
        $plan = TrophyColors::plan($first, $rows[0]['color']);
        $names = implode(', ', array_map(fn (array $r) => ($r['copies'] > 1 ? $r['copies'].' × ' : '').(self::line($r) ?: '—'), $rows));
        $note = mb_substr(__('trophy.order.series_note', ['n' => $total, 'names' => $names, 'token' => substr($token, 0, 8)]), 0, 500);

        return $this->orders->create($user, $first, 'standard', 'standard', null, 1, 1.0, $plan ? (int) $plan['slot']->farm_color_id : null, 'auto', null, null, null, null, null, $material, null, $session,
            ['note' => $note, 'series' => true, 'series_order' => ['token' => $token, 'pieces' => $rows]]);
    }

    /**
     * The series is priced by hand (no band for the figure's size): the operator gets the lines and the contact, nothing is ordered and
     * nobody pays (docs/AX.md §19).
     *
     * @param  list<array{file: ModelFile, copies: int, name: string, dedication: string}>  $items
     */
    public function inquiry(array $items, string $token, string $email, ?string $phone, array $quote): void
    {
        $lines = [__('trophy.inquiry.mail_contact', ['email' => $email, 'phone' => $phone ?: '—']), __('trophy.inquiry.mail_size', ['mm' => $quote['size_mm'] !== null ? (int) round((float) $quote['size_mm']) : '—'])];
        foreach ($items as $item) {
            $lines[] = $item['copies'].' × '.self::line($item).(($item['color'] ?? null) !== null ? ' ['.$item['color'].']' : '').' ('.$item['file']->uuid.')';
        }
        $this->flow->alertAdmin(__('trophy.inquiry.mail_subject', ['n' => (int) $quote['count']]), null, $lines, 'problem', null, null, true);
    }
}
