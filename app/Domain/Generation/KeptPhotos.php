<?php

namespace App\Domain\Generation;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The customer's own front photo of a statue made from a photo (a pet, a bust, a figure), kept for a short time so that we
 * can see what was sent: Roman, 14 Dec 2026, after a refused "Rex" and deformed statues nobody could look into, because
 * the photo was gone the moment the clean picture replaced it (PhotoPrep::clean) or the check refused it. A copy is taken
 * as the photo comes, for every outcome (made, refused, asked who is to be on it); its name goes to the pass
 * (PassLog option `kept_photo`) and the admin sees it there (/admin/farm/passes). Only the admin, never a third party, no
 * training. matplace:prune deletes it after days(); AI_PHOTO_KEEP_DAYS=0 keeps nothing and deletes what was kept.
 */
final class KeptPhotos
{
    public const DIR = 'kept-photos';

    public const KINDS = ['pet', 'bust', 'figure'];

    /** What a kept photo may be named: the day it came, a random part, an image extension. */
    public const NAME = '/^\d{8}-[a-z0-9]{20}\.(jpe?g|png|webp|gif|heic|heif|avif)$/';

    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic', 'heif', 'avif'];

    public static function days(): int
    {
        return max(0, (int) config('ai.photo_keep_days', 14));
    }

    /** A copy of the photo, its name, or null (switched off, another kind, nothing there, the disk failed: the request goes on). */
    public function keep(string $absPath, ?string $kind, ?string $ext = null): ?string
    {
        if (self::days() === 0 || ! in_array($kind, self::KINDS, true) || ! is_file($absPath)) {
            return null;
        }
        $ext = strtolower((string) ($ext ?: pathinfo($absPath, PATHINFO_EXTENSION)));
        $name = now()->format('Ymd').'-'.Str::lower(Str::random(20)).'.'.(in_array($ext, self::EXTENSIONS, true) ? $ext : 'jpg');
        try {
            Storage::disk('local')->put(self::DIR.'/'.$name, (string) file_get_contents($absPath));
        } catch (\Throwable $e) {
            Log::warning('The photo was not kept', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }

        return $name;
    }

    /** The absolute path of a kept photo, or null when the name is not one or the photo is gone. */
    public static function path(string $name): ?string
    {
        if (! preg_match(self::NAME, $name)) {
            return null;
        }
        $abs = Storage::disk('local')->path(self::DIR.'/'.$name);

        return is_file($abs) ? $abs : null;
    }

    /** Deletes the kept photos older than days() (all of them when switched off); how many went. */
    public function prune(bool $dry = false): int
    {
        $disk = Storage::disk('local');
        $limit = time() - self::days() * 86400;
        $gone = 0;
        foreach ($disk->files(self::DIR) as $rel) {
            if (@filemtime($disk->path($rel)) < $limit) {
                $gone++;
                $dry || $disk->delete($rel);
            }
        }

        return $gone;
    }
}
