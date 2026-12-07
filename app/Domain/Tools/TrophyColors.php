<?php

namespace App\Domain\Tools;

use App\Domain\Farm\OrderService;
use App\Domain\Farm\Palette;
use App\Domain\Files\PaintedColors;
use App\Models\FarmColor;
use App\Models\FarmPrinterSlot;
use App\Models\ModelFile;
use Illuminate\Support\Collection;

/**
 * The colour of a trophy's figure by its placing (docs/AX.md §18; the owner, 5 Dec 2026): gold, silver, bronze. A row of a series names
 * it in a word ("zlatá", "silver", "bronce") or gets it from a placing that starts with 1., 2., 3. The colour is the figure's and the
 * lettering's (gold lettering with a gold figure, as always; all three read well on the black base), the base stays black.
 *
 * The colours are the farm's own spools: the catalogue's gold, silver and copper (database/data/farm_filaments.json). A colour is on
 * offer when a machine that changes spools by itself holds a plain spool that near to it (spool()); without one the piece is made in
 * the colours a trophy always had and the page says so. The order of a piece names that spool as the figure's colour (pick()).
 */
final class TrophyColors
{
    public const KEYS = ['gold', 'silver', 'bronze'];

    /** The figure in each colour: the hex of the farm's silk gold, silver and copper. */
    public const HEX = ['gold' => '#d4a531', 'silver' => '#c0c2c5', 'bronze' => '#b87333'];

    /** The placing each colour stands for. */
    public const PLACE = [1 => 'gold', 2 => 'silver', 3 => 'bronze'];

    /** How a row names a colour (lower case, no accents), in the three languages of the page. */
    public const WORDS = [
        'gold' => ['zlata', 'zlaty', 'zlate', 'zlato', 'gold', 'golden', 'oro', 'dorada', 'dorado'],
        'silver' => ['stribrna', 'stribrny', 'stribrne', 'stribro', 'silver', 'plata', 'plateada', 'plateado'],
        'bronze' => ['bronzova', 'bronzovy', 'bronzove', 'bronz', 'bronze', 'bronce', 'medena', 'medeny', 'copper', 'cobre'],
    ];

    /** A spool further than this from the colour (CIE76 in Lab, Palette::distance) is not that colour: grey is not silver, rose gold not bronze. */
    public const MAX_DISTANCE = 12.0;

    /** The black of the base (engines.paint.auto_palette): a figure in a colour this near to it would vanish into it, so it is never offered. */
    public const BASE_HEX = '#1b1b1d';

    /** The participants' colour the page starts with when the farm has it (the owner, 6 Dec 2026: never black): white. */
    public const PARTICIPANT_DEFAULT_HEX = '#f4f4f2';

    /**
     * A colour of a trophy: gold, silver, bronze, or (the participants of a tournament, docs/AX.md §20) the hex of a farm colour as
     * "#rrggbb" – any spool the page offers (others()). Null for anything else.
     */
    public static function known(mixed $key): ?string
    {
        if (! is_string($key)) {
            return null;
        }
        if (in_array($key, self::KEYS, true)) {
            return $key;
        }

        return preg_match('/^#[0-9a-f]{6}$/i', $key) ? strtolower($key) : null;
    }

    public static function hex(mixed $key): ?string
    {
        $key = self::known($key);

        return $key === null ? null : (self::HEX[$key] ?? $key);
    }

    /** The validation rule of a colour sent by the page: gold, silver, bronze or "#rrggbb". */
    public static function rule(): string
    {
        return 'regex:/^(gold|silver|bronze|#[0-9a-fA-F]{6})$/';
    }

    /** The colour said in words: "zlatá", or the name of the farm's colour of that hex ("Bílá"), else the hex. */
    public static function label(mixed $key): string
    {
        $key = self::known($key);
        if ($key === null) {
            return '';
        }
        if (in_array($key, self::KEYS, true)) {
            return (string) __('trophy.color.'.$key);
        }
        $color = FarmColor::whereRaw('lower(hex) = ?', [$key])->orderBy('id')->first();

        return $color ? mb_strtolower($color->displayName()) : $key;
    }

    /**
     * The colours the participants of a tournament may have (docs/AX.md §20; the owner, 6 Dec 2026: the customer picks them in the entry
     * form, never black): gold, silver and bronze when loaded, then every other plain spool the farm can print a trophy from now (a
     * machine that changes spools, enough on it), one per colour, none near the black of the base. Each: key (gold/silver/bronze or the
     * hex), hex, name. `default` is the key the page starts with: white when loaded, else the first that is not gold, silver or bronze,
     * else the first.
     *
     * @return array{list: list<array{key: string, hex: string, name: string}>, default: ?string}
     */
    public static function others(): array
    {
        $list = [];
        foreach (self::KEYS as $key) {
            if (self::spool($key) !== null) {
                $list[$key] = ['key' => $key, 'hex' => self::HEX[$key], 'name' => (string) __('trophy.color.'.$key)];
            }
        }
        foreach (self::loaded('standard')->sortBy(fn (FarmPrinterSlot $s) => [$s->color->material?->finish === 'silk' ? 0 : 1, $s->color->id]) as $slot) {
            $hex = strtolower((string) $slot->color->hex);
            if ($slot->color->isPatterned() || ! preg_match('/^#[0-9a-f]{6}$/', $hex) || Palette::distance($hex, self::BASE_HEX) <= self::MAX_DISTANCE
                || isset($list[$hex]) || collect(self::HEX)->contains(fn (string $h) => Palette::distance($hex, $h) <= self::MAX_DISTANCE)) {
                continue;
            }
            $list[$hex] = ['key' => $hex, 'hex' => $hex, 'name' => mb_strtolower($slot->color->displayName())];
        }
        $list = array_values($list);
        $white = collect($list)->filter(fn (array $c) => Palette::distance($c['hex'], self::PARTICIPANT_DEFAULT_HEX) <= self::MAX_DISTANCE)
            ->sortBy(fn (array $c) => Palette::distance($c['hex'], self::PARTICIPANT_DEFAULT_HEX))->first();
        $plain = collect($list)->first(fn (array $c) => ! in_array($c['key'], self::KEYS, true));

        return ['list' => $list, 'default' => ($white ?? $plain ?? $list[0] ?? null)['key'] ?? null];
    }

    /** The colour a word names ("Zlatá", "silver"), null for any other text. */
    public static function fromWord(string $word): ?string
    {
        $plain = Palette::plain($word);
        foreach (self::WORDS as $key => $words) {
            if ($plain !== '' && in_array($plain, $words, true)) {
                return $key;
            }
        }

        return null;
    }

    /** The colour of a placing: a text that starts with 1., 2. or 3. ("1. místo", "2.", "3rd place", "1.º"), null for any other. */
    public static function fromPlace(string $place): ?string
    {
        return preg_match('/^\s*([1-3])(?:\s*[.ºª°](?!\d)|(?:st|nd|rd|er|do|ro)\b)/iu', $place, $m) ? self::PLACE[(int) $m[1]] : null;
    }

    /**
     * The spool the figure of this colour prints from: a plain one within MAX_DISTANCE of the colour, loaded with enough on it in a
     * machine that changes spools by itself and takes orders now (the trophy prints figure, base and lettering on one plate); the
     * nearest one, a silk before another finish as near. Null when the farm has none.
     */
    public static function spool(mixed $key, string $quality = 'standard'): ?FarmPrinterSlot
    {
        $hex = self::hex($key);
        if ($hex === null) {
            return null;
        }

        return self::loaded($quality)
            ->filter(fn (FarmPrinterSlot $s) => ! $s->color->isPatterned() && Palette::distance((string) $s->color->hex, $hex) <= self::MAX_DISTANCE)
            ->sortBy(fn (FarmPrinterSlot $s) => [round(Palette::distance((string) $s->color->hex, $hex), 1) + ($s->color->material?->finish === 'silk' ? 0 : 3), $s->printer->readyForAutoStart() ? 0 : 1, $s->id])
            ->first();
    }

    /**
     * The three colours for the page: whether the farm has the spool now and what it is called.
     *
     * @return array<string, array{hex: string, available: bool, spool: ?string}>
     */
    public static function offer(): array
    {
        $out = [];
        foreach (self::KEYS as $key) {
            $slot = self::spool($key);
            $out[$key] = ['hex' => self::HEX[$key], 'available' => $slot !== null, 'spool' => $slot?->color->displayName()];
        }

        return $out;
    }

    /**
     * The colours of the order of a piece in this colour: the part of the painted file that is the figure (and the lettering) from the
     * colour's spool, every other part (the base) from the spool of that machine nearest to its own colour. The first part's colour is
     * the order's first colour, the others are named by part (OrderService::create). Null when the farm has no such spool now, or the
     * file has no parts in colours: the order is then made as it always was.
     *
     * @return array{color: int, parts: array<string, int>}|null
     */
    public static function pick(ModelFile $print, mixed $key, string $quality = 'standard'): ?array
    {
        $slot = self::spool($key, $quality);
        $parts = OrderService::designParts($print);
        if ($slot === null || count($parts) < 2) {
            return null;
        }
        $machine = collect([$slot])->concat(app(OrderService::class)->secondSpools($slot));
        $ids = [];
        foreach ($parts as $part) {
            $hex = (string) PaintedColors::partHex($print, $part);
            // the figure and the lettering carry the colour itself; the base its own (black)
            $near = Palette::distance($hex, (string) self::hex($key)) < 1.0 ? $slot
                : $machine->sortBy(fn (FarmPrinterSlot $s) => Palette::distance((string) $s->color?->hex, $hex) + ($s->color?->isPatterned() ? 0.01 : 0))->first();
            // never another colour for a part (Roman, 7 Dec 2026): a base whose black this machine lacks leaves the colours to the order page
            if (Palette::distance((string) $near->color?->hex, $hex) > self::MAX_DISTANCE) {
                return null;
            }
            $ids[$part] = (int) $near->farm_color_id;
        }
        if (! in_array((int) $slot->farm_color_id, $ids, true)) {
            return null;   // the file is not in this colour (made before the spool came, or in the colours a trophy always had)
        }
        $first = array_shift($ids);

        return ['color' => $first, 'parts' => $ids];
    }

    /**
     * The spools of a piece of a series ordered as one order (docs/AX.md §19, TrophySeriesPrints), on ONE machine that changes spools by
     * itself: with a colour, the machine of that colour's spool (spool()) and the parts in it as pick() gives them; without one (or when
     * the colour's spool is gone) the trophy's own colours (gold figure or white, black base, gold name), every part from the spool of
     * the machine nearest to its colour, the machine whose spools come nearest altogether. `slot` is the spool of the first part (the
     * order's first colour), `parts` the colours of the others (OrderService::spoolsForParts). Null when no machine with a changer holds
     * spools for it, or the file has no parts in colours.
     *
     * @return array{slot: FarmPrinterSlot, parts: array<string, int>, color: ?string}|null
     */
    public static function plan(ModelFile $print, mixed $key, string $quality = 'standard'): ?array
    {
        $parts = OrderService::designParts($print);
        if (count($parts) < 2) {
            return null;
        }
        $key = self::known($key);
        if ($key !== null && ($pick = self::pick($print, $key, $quality)) !== null && ($slot = self::spool($key, $quality)) !== null) {
            $machine = collect([$slot])->concat(app(OrderService::class)->secondSpools($slot));
            $first = $machine->first(fn (FarmPrinterSlot $s) => (int) $s->farm_color_id === (int) $pick['color']) ?? $slot;

            return ['slot' => $first, 'parts' => $pick['parts'], 'color' => $key];
        }
        $hexes = array_map(fn (string $part) => (string) PaintedColors::partHex($print, $part), $parts);
        $best = null;
        foreach (self::loaded($quality)->groupBy('farm_printer_id') as $spools) {
            $ids = [];
            $cost = 0.0;
            foreach ($parts as $i => $part) {
                $near = $spools->sortBy(fn (FarmPrinterSlot $s) => [Palette::distance((string) $s->color->hex, $hexes[$i]) + ($s->color->isPatterned() ? 0.01 : 0), $s->id])->first();
                $ids[$part] = $near;
                $cost += Palette::distance((string) $near->color->hex, $hexes[$i]);
            }
            if ($best === null || $cost < $best['cost'] - 0.001) {
                $best = ['cost' => $cost, 'ids' => $ids];
            }
        }
        if ($best === null) {
            return null;
        }
        $first = $best['ids'][$parts[0]];

        return ['slot' => $first, 'parts' => array_map(fn (FarmPrinterSlot $s) => (int) $s->farm_color_id, array_slice($best['ids'], 1, null, true)), 'color' => null];
    }

    /**
     * Every spool a multi-colour print can start from now: enabled, loaded with enough, in an enabled machine that is online, takes the
     * quality and changes spools by itself (the rules of OrderService::offeredColors, machine by machine).
     *
     * @return Collection<int, FarmPrinterSlot>
     */
    private static function loaded(string $quality): Collection
    {
        return FarmPrinterSlot::with(['color.material', 'printer'])
            ->where('enabled', true)->whereNotNull('farm_color_id')
            ->whereHas('printer', fn ($q) => $q->where('enabled', true))
            ->whereHas('color', fn ($q) => $q->where('enabled', true)->whereHas('material', fn ($m) => $m->where('enabled', true)))
            ->get()
            ->filter(fn (FarmPrinterSlot $s) => $s->printer->changesSpools() && $s->printer->isOnline() && $s->printer->takesQuality($quality) && $s->availableGrams() >= OrderService::MIN_SPOOL_G && $s->mayOffer())
            ->values();
    }
}
