<?php

namespace App\Domain\Tools;

/**
 * The ready-made figures of /tools/trophy (docs/AX.md §8, §11): our own models in resources/trophy/, detailed statuettes made once by
 * the 3D generator and brought to a printable body by scripts/trophy_gallery.py and scripts/trophy_variants.py. Each is 100 mm high,
 * one watertight body standing on a flat bottom at z = 0; the page offers them as tiles and the maker puts a base under them.
 *
 * A sport (KEYS: the cup, the star, the medal, the ball and the sports) has several figures to choose from: the first is `<key>`
 * (the figure of round 2; old links keep working), the others are `<key>_2` … `<key>_n`. A figure whose two files are not in the
 * repo is not offered; a sport is offered when its first figure is there.
 */
final class TrophyGallery
{
    public const KEYS = ['cup', 'star', 'medal', 'football', 'ball', 'hockey', 'hockey_goalie', 'golf', 'minigolf', 'tennis', 'floorball', 'basketball', 'volleyball',
        'nohejbal', 'handball', 'runner', 'cyclist', 'swimmer', 'skier', 'table_tennis', 'darts', 'chess', 'fishing', 'bowling', 'pool'];

    /** Keys of round 1 that were renamed: a link or a request with the old key still gets its figure. */
    public const ALIASES = ['bicycle' => 'cyclist'];

    /** The highest number a variant may have (`<key>_2` … `<key>_12`). */
    public const MAX_VARIANTS = 12;

    /** @return list<string> the sports that are there (their first figure has both files), in the order of the tiles */
    public static function keys(): array
    {
        return array_values(array_filter(self::KEYS, fn (string $k) => self::there($k)));
    }

    /** @return list<string> the figures of one sport that are there: `<key>` first, then its variants by their number */
    public static function variants(string $key): array
    {
        if (! in_array($key, self::KEYS, true) || ! self::there($key)) {
            return [];
        }
        $out = [$key];
        for ($n = 2; $n <= self::MAX_VARIANTS; $n++) {
            if (self::there($key.'_'.$n)) {
                $out[] = $key.'_'.$n;
            }
        }

        return $out;
    }

    /** @return list<string> every figure that is there, sport by sport */
    public static function figures(): array
    {
        return array_merge(...array_map(fn (string $k) => self::variants($k), self::KEYS));
    }

    /** The sport a figure belongs to (`football_3` → `football`), or null when there is no such figure. */
    public static function sport(string $key): ?string
    {
        $key = self::resolve($key);
        if ($key === null) {
            return null;
        }

        return in_array($key, self::KEYS, true) ? $key : (string) preg_replace('/_\d+$/', '', $key);
    }

    /** The key as it is today (an old name resolved), or null when there is no such figure. */
    public static function resolve(string $key): ?string
    {
        $key = self::ALIASES[$key] ?? $key;
        $sport = in_array($key, self::KEYS, true) ? $key : (preg_match('/^([a-z_]+)_(\d{1,2})$/', $key, $m) && (int) $m[2] >= 2 && (int) $m[2] <= self::MAX_VARIANTS && $m[2] === (string) (int) $m[2] ? $m[1] : null);

        return $sport !== null && in_array($sport, self::KEYS, true) && self::there($sport) && self::there($key) ? $key : null;
    }

    /** @return list<string> what a request may name: the figures and the old names of those that are there */
    public static function accepted(): array
    {
        $figures = self::figures();

        return array_values(array_merge($figures, array_keys(array_filter(self::ALIASES, fn (string $to) => in_array($to, $figures, true)))));
    }

    public static function has(string $key): bool
    {
        return self::resolve($key) !== null;
    }

    public static function stlPath(string $key): ?string
    {
        return ($k = self::resolve($key)) !== null ? resource_path('trophy/'.$k.'.stl') : null;
    }

    public static function previewPath(string $key): ?string
    {
        return ($k = self::resolve($key)) !== null ? resource_path('trophy/'.$k.'.png') : null;
    }

    /**
     * The tiles of the window, one a sport: key (= its first figure), the customer's words, the address of the preview picture and
     * the figures to choose from (`variants`: key and picture; the first is the sport's own key).
     */
    public static function tiles(): array
    {
        return array_map(fn (string $k) => ['key' => $k, 'label' => __('trophy.figure.'.$k), 'image' => self::image($k),
            'variants' => array_map(fn (string $v) => ['key' => $v, 'image' => self::image($v)], self::variants($k))], self::keys());
    }

    /** The address of a figure's picture; it changes with the file, so a figure made again is not shown from the browser's store. */
    private static function image(string $key): string
    {
        return route('trophy.figure', ['key' => $key]).'?v='.substr(md5((string) @filemtime(resource_path('trophy/'.$key.'.png'))), 0, 6);
    }

    private static function there(string $key): bool
    {
        return is_file(resource_path('trophy/'.$key.'.stl')) && is_file(resource_path('trophy/'.$key.'.png'));
    }
}
