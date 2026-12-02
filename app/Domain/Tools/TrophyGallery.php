<?php

namespace App\Domain\Tools;

/**
 * The ready-made figures of /tools/trophy (docs/AX.md): our own models in resources/trophy/, made by
 * engines/python/trophy_figures.py (a ball, a cup, a star, a medal, a bicycle, a runner). Each is about 100 mm high, one
 * watertight body standing on a flat bottom at z = 0; the page offers them as tiles and the maker puts a base under them.
 */
final class TrophyGallery
{
    public const KEYS = ['ball', 'cup', 'star', 'medal', 'bicycle', 'runner'];

    /** @return list<string> */
    public static function keys(): array
    {
        return self::KEYS;
    }

    public static function has(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }

    public static function stlPath(string $key): ?string
    {
        return self::has($key) && is_file($p = resource_path('trophy/'.$key.'.stl')) ? $p : null;
    }

    public static function previewPath(string $key): ?string
    {
        return self::has($key) && is_file($p = resource_path('trophy/'.$key.'.png')) ? $p : null;
    }

    /** The tiles of the window: key, the customer's words, the address of the preview picture. */
    public static function tiles(): array
    {
        return array_map(fn (string $k) => ['key' => $k, 'label' => __('trophy.figure.'.$k), 'image' => route('trophy.figure', ['key' => $k])], self::KEYS);
    }
}
