<?php

namespace App\Domain\Catalog;

use Illuminate\Support\Facades\Storage;

/** Build small WebP files on import or from the CLI, never while rendering a listing. */
final class TileImages
{
    private const WIDTHS = [320, 576];

    /** The public disk also holds the originals. A replaced original must not reuse its previous thumbnails. */
    private static function prefix(?string $path): ?string
    {
        if (! $path || ! str_starts_with($path, 'catalog/') || str_contains($path, '..')) {
            return null;
        }
        $file = Storage::disk('public')->path($path);
        if (! is_file($file)) {
            return null;
        }
        $hash = sha1($path.'|'.filemtime($file).'|'.filesize($file));

        return 'catalog-tiles/'.substr($hash, 0, 2).'/'.$hash;
    }

    /** @return array<int, string> Available widths only. Originals and remote previews remain the fallback. */
    public static function urls(?string $path): array
    {
        if (! $prefix = self::prefix($path)) {
            return [];
        }
        $disk = Storage::disk('public');
        $urls = [];
        foreach (self::WIDTHS as $width) {
            $name = "{$prefix}-{$width}.webp";
            if ($disk->exists($name)) {
                $urls[$width] = $disk->url($name);
            }
        }

        return $urls;
    }

    /** Number of new files. Missing, invalid and already small images are left alone. */
    public static function make(?string $path): int
    {
        if (! function_exists('imagewebp') || ! ($prefix = self::prefix($path))) {
            return 0;
        }
        $disk = Storage::disk('public');
        $file = $disk->path($path);
        $info = @getimagesize($file);
        if (! $info || $info[0] * $info[1] > 16000000 || filesize($file) > 12000000) {
            return 0;
        }

        $image = null;
        $count = 0;
        foreach (self::WIDTHS as $width) {
            $name = "{$prefix}-{$width}.webp";
            if ($info[0] <= $width || $disk->exists($name)) {
                continue;
            }
            $image ??= @imagecreatefromstring((string) file_get_contents($file));
            if (! $image) {
                break;
            }
            $height = max(1, (int) round($info[1] * $width / $info[0]));
            $small = imagecreatetruecolor($width, $height);
            imagealphablending($small, false);
            imagesavealpha($small, true);
            imagecopyresampled($small, $image, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
            ob_start();
            imagewebp($small, null, 80);
            $bytes = (string) ob_get_clean();
            if ($bytes !== '' && $disk->put($name, $bytes)) {
                $count++;
            }
        }

        return $count;
    }
}
