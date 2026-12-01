<?php

namespace App\Domain\Files;

use App\Models\ModelFile;
use Illuminate\Support\Facades\Cache;

/**
 * How long a file like this one is processed, for the page that waits ("usually about 12 s", docs/AN.md §27.3): the median of
 * the last files of the same format and about the same size (half to double), from the times ProcessModelFile keeps. Null
 * with fewer than three of them: a number nobody measured is not said.
 */
final class ProcessingTime
{
    private const SAMPLE = 12;

    private const LEAST = 3;

    public static function expected(ModelFile $file): ?int
    {
        $size = (int) $file->size_bytes;
        if ($size <= 0) {
            return null;
        }
        // sizes about the same share one answer for a few minutes
        $bucket = (int) round(2 * log($size, 2));
        $seconds = Cache::remember("processing-time:{$file->ext}:{$bucket}", 300, function () use ($file, $bucket) {
            $around = 2 ** ($bucket / 2);
            $took = ModelFile::query()->where('ext', $file->ext)->where('status', ModelFile::STATUS_READY)->where('origin', 'upload')
                ->whereBetween('size_bytes', [(int) ($around / 2), (int) ($around * 2)])->where('created_at', '>', now()->subDays(60))->whereNotNull('timings')
                ->latest('id')->limit(self::SAMPLE)->pluck('timings')
                ->map(fn ($t) => is_string($t) ? json_decode($t, true) : $t)
                ->filter(fn ($t) => is_array($t) && isset($t['started'], $t['finished']) && $t['finished'] >= $t['started'])
                ->map(fn ($t) => (float) $t['finished'] - (float) $t['started'])->values();

            return $took->count() < self::LEAST ? 0 : max(1, (int) ceil((float) $took->median()));
        });

        return $seconds > 0 ? (int) $seconds : null;
    }
}
