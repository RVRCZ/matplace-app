<?php

namespace App\Domain\Tools;

/**
 * The ready-made figures of /tools/trophy (docs/AX.md §8): our own models in resources/trophy/, since round 2 detailed statuettes
 * made once by the 3D generator and brought to a printable body by scripts/trophy_gallery.py (the cup, the star, the medal, the ball
 * and the sports). Each is 100 mm high, one watertight body standing on a flat bottom at z = 0; the page offers them as tiles and
 * the maker puts a base under them. A key whose files are not in the repo is not offered.
 */
final class TrophyGallery
{
    public const KEYS = ['cup', 'star', 'medal', 'football', 'ball', 'hockey', 'hockey_goalie', 'golf', 'minigolf', 'tennis', 'floorball', 'basketball', 'volleyball',
        'handball', 'runner', 'cyclist', 'swimmer', 'skier', 'table_tennis', 'darts', 'chess', 'fishing', 'bowling', 'pool'];

    /** Keys of round 1 that were renamed: a link or a request with the old key still gets its figure. */
    public const ALIASES = ['bicycle' => 'cyclist'];

    /** @return list<string> the figures that are there, in the order of the tiles */
    public static function keys(): array
    {
        return array_values(array_filter(self::KEYS, fn (string $k) => is_file(resource_path('trophy/'.$k.'.stl')) && is_file(resource_path('trophy/'.$k.'.png'))));
    }

    /** The key as it is today (an old name resolved), or null when there is no such figure. */
    public static function resolve(string $key): ?string
    {
        $key = self::ALIASES[$key] ?? $key;

        return in_array($key, self::keys(), true) ? $key : null;
    }

    /** @return list<string> what a request may name: the keys and the old names of those that are there */
    public static function accepted(): array
    {
        return array_values(array_merge(self::keys(), array_keys(array_filter(self::ALIASES, fn (string $to) => in_array($to, self::keys(), true)))));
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

    /** The tiles of the window: key, the customer's words, the address of the preview picture. */
    public static function tiles(): array
    {
        return array_map(fn (string $k) => ['key' => $k, 'label' => __('trophy.figure.'.$k), 'image' => route('trophy.figure', ['key' => $k])], self::keys());
    }
}
