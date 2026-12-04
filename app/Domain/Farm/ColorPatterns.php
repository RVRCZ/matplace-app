<?php

namespace App\Domain\Farm;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A filament that is more colours than one (Roman, 3 Dec 2026; docs/AL.md §27): a dual (co-extruded, one colour from
 * one side and the other from the other), a triple, a rainbow (the colour changes along the spool). `farm_colors.pattern`
 * says which, `farm_colors.hexes` carries the real colours; `hex` stays the one colour everything that needs a single
 * value reads (the 3D preview, the slicer, the nearest spool of a design).
 *
 * The one place that says how such a colour is drawn as a dot: `css()` here, `dotCss()` in resources/js/calc/color_dot.ts
 * (the same text, a test compares them by example).
 */
final class ColorPatterns
{
    public const SOLID = 'solid';

    public const DUAL = 'dual';

    public const TRIPLE = 'triple';

    public const RAINBOW = 'rainbow';

    /** In the order the pickers show the groups of one kind of plastic. */
    public const KINDS = [self::SOLID, self::DUAL, self::TRIPLE, self::RAINBOW];

    /** How many colours a pattern carries: [least, most]. */
    public const COUNTS = [self::DUAL => [2, 2], self::TRIPLE => [3, 3], self::RAINBOW => [3, 8]];

    /** The width of farm_colors.pattern (MariaDB enforces it, SQLite does not). */
    public const COLUMN_WIDTH = 16;

    private const HEX = '/^#[0-9a-f]{6}$/';

    // the plain silks of the catalogue the duals and triples are made of
    private const GOLD = '#d4a531';

    private const RED = '#d1232a';

    private const PURPLE = '#7b2d8e';

    private const BLUE = '#1f5fbf';

    private const COPPER = '#b87333';

    private const ORANGE = '#f47a20';

    private const BLACK = '#1b1b1d';

    private const GREEN = '#2e9e4f';

    /**
     * The patterned spools of the catalogue as it stood on 3 Dec 2026, by their codes (codes never change): the pattern,
     * its colours read from the name, and a name without the repeated "PLA Silk Dual" where the row had one
     * (`name` / `name_en`; null = the name stays). A first guess: the owner corrects the colours in the admin.
     *
     * @var array<string, array{0: string, 1: list<string>, 2: ?string, 3: ?string}>
     */
    public const CATALOGUE = [
        '57_PLA_Silk_dualni_zlata_cervena_Silk_Gold' => [self::DUAL, [self::GOLD, self::RED], 'zlatá/červená', 'gold / red'],
        '22_PLA_Silk_dual_purple_blue' => [self::DUAL, [self::PURPLE, self::BLUE], null, null],
        '26_PLA_Silk_DUAL_GOLD&Purple' => [self::DUAL, [self::GOLD, self::PURPLE], null, null],
        '26_PLA_Silk_DUAL_Gold&Red' => [self::DUAL, [self::GOLD, self::RED], null, null],
        'PLA_Silk_PLA_Silk_Dual_Black_Purple' => [self::DUAL, [self::BLACK, self::PURPLE], 'černá/fialová', 'black / purple'],
        'PLA_Silk_PLA_Silk_Dual_Blue_Black' => [self::DUAL, [self::BLACK, self::BLUE], 'černá/modrá', 'black / blue'],
        'PLA_Silk_Dual_Silk_Blue_Red_Matolace' => [self::DUAL, [self::BLUE, self::RED], 'modrá/červená', 'blue / red'],
        '01_SILK_Green_Purple_Copper' => [self::TRIPLE, [self::GREEN, self::PURPLE, self::COPPER], null, null],
        '28_a_PLA_Silk_BLUE_PURPLE_ORANGE' => [self::TRIPLE, [self::BLUE, self::PURPLE, self::ORANGE], null, null],
        '28_PLA_Silk_Triplet_Green_Purple_Copper' => [self::TRIPLE, [self::GREEN, self::PURPLE, self::COPPER], null, null],
        '29_PLA_Silka_Rainbow_Candy_Rainbow' => [self::RAINBOW, ['#f7a8c8', '#a5c8f2', '#f8e58c', '#a8e6c9'], null, null],
        '29_PLA_Silk_Rainbow_Vibrant_Rainbow' => [self::RAINBOW, ['#e02b2b', '#f6c915', '#2e9e4f', '#1f6fd6', '#7b2d8e'], null, null],
        '29_XX_PLA_SILK_RAINBOW_romantic_rainbow' => [self::RAINBOW, ['#f49ac1', '#c86bc0', '#7b4fc4', '#5f8fe0'], null, null],
        'PLA_Silk_Rainbow_Fire_Red_Spectrum' => [self::RAINBOW, ['#a81818', '#d1232a', '#f47a20', '#d4a531'], 'duhová Fire Red', 'Fire Red rainbow'],
        'PLA_Silk_Ocean_Melange_Rainbow_Spectrum' => [self::RAINBOW, ['#1f5fbf', '#1fa3b5', '#2bb58a', '#2e9e4f'], 'duhová Ocean Melange', 'Ocean Melange rainbow'],
        '17_PLA_LUMIOUS_RAINBOW' => [self::RAINBOW, ['#9bff8a', '#7ac8ff', '#ffa7d8'], null, null],
    ];

    /**
     * A pattern with its colours as they may be stored and drawn: lower-case hexes, the right count; anything else is
     * a plain colour.
     *
     * @return array{0: string, 1: ?list<string>}
     */
    public static function clean(mixed $pattern, mixed $hexes): array
    {
        $count = self::COUNTS[is_string($pattern) ? $pattern : ''] ?? null;
        if ($count === null || ! is_array($hexes)) {
            return [self::SOLID, null];
        }
        $list = [];
        foreach ($hexes as $hex) {
            $hex = is_string($hex) ? strtolower(trim($hex)) : '';
            if (preg_match(self::HEX, $hex) !== 1) {
                return [self::SOLID, null];
            }
            $list[] = $hex;
        }

        return count($list) >= $count[0] && count($list) <= $count[1] ? [(string) $pattern, $list] : [self::SOLID, null];
    }

    /**
     * The CSS `background` of a colour's dot. Plain: the colour. Dual: two halves with a hard diagonal edge. Triple:
     * three sectors. Rainbow: a smooth turn through its own colours, back to the first so there is no seam.
     *
     * @param  list<string>|null  $hexes
     */
    public static function css(?string $hex, mixed $pattern = self::SOLID, mixed $hexes = null): string
    {
        [$pattern, $list] = self::clean($pattern, $hexes);
        $plain = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $hex) === 1 ? (string) $hex : '#ffffff';

        return match ($pattern) {
            self::DUAL => "linear-gradient(135deg, {$list[0]} 0 50%, {$list[1]} 50% 100%)",
            self::TRIPLE => "conic-gradient({$list[0]} 0 120deg, {$list[1]} 120deg 240deg, {$list[2]} 240deg 360deg)",
            self::RAINBOW => 'conic-gradient('.implode(', ', [...$list, $list[0]]).')',
            default => $plain,
        };
    }

    /**
     * Marks the patterned spools of CATALOGUE that are in this database: pattern, colours, the tidied name, and `hex`
     * = the first colour of a dual or a triple (the preview shows a real colour of the spool instead of the muddy
     * average; a rainbow keeps the hex it has). Only rows still plain are touched, so what the owner corrected in the
     * admin stays and a second run changes nothing. A database without the table, the columns or the rows: nothing.
     *
     * @return list<string> the codes that were marked
     */
    public static function fill(): array
    {
        if (! Schema::hasTable('farm_colors') || ! Schema::hasColumn('farm_colors', 'pattern') || ! Schema::hasColumn('farm_colors', 'hexes')) {
            return [];
        }
        $done = [];
        foreach (self::CATALOGUE as $code => [$pattern, $hexes, $name, $nameEn]) {
            $set = ['pattern' => $pattern, 'hexes' => json_encode($hexes)]
                + ($pattern === self::RAINBOW ? [] : ['hex' => $hexes[0]])
                + ($name !== null ? ['name' => $name, 'name_en' => $nameEn] : []);
            // the query builder, not the model: a migration must not depend on what the model looks like later
            $n = DB::table('farm_colors')->where('code', $code)->where(fn ($q) => $q->whereNull('pattern')->orWhere('pattern', self::SOLID))->update($set);
            if ($n > 0) {
                $done[] = $code;
            }
        }

        return $done;
    }
}
