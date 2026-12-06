<?php

namespace App\Domain\Tools;

use App\Jobs\ProcessModelFile;
use App\Models\AnonymousSession;
use App\Models\ModelFile;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A map of a place from measurements ordered in its colours (Roman, 6 Dec 2026: "Pokračovat" always led to a one-colour
 * order). The map's colour project (`model.stl.design.3mf`, its parts sharing the tools of a printer, MAP_TOOLS) becomes
 * a file of its own that goes the way of a painted 3MF (App\Domain\Files\PaintedColors, docs/AL.md §14): its colours read
 * when it is processed, a part per colour from the nearest spools, the project sliced on one plate with the colours mapped.
 *
 * Such a file prints in colour on a tool changer only (the Prusa Core One INDX, FarmPrinter::isToolChanger): a map of eight
 * colours on a Kobra X changes the spool in the ACE hundreds of times ("peklo pro obsluhu"), so neither the order page nor
 * the order's machine nor the slice take any other machine for it (ModelFile::toolChangerOnly). In one colour it prints
 * anywhere, as every painted file; the map page keeps its own one-colour way too (the map's clean solid, model.stl).
 *
 * The file: origin `map_colours`, origin_ref the map's uuid, tool_params {map, notes: {method, print, scale}} (the map's
 * notes the print and the estimate read, MapBuilder::isMeasured). One per map: asked for again, the same file is given.
 */
final class MapColours
{
    public const ORIGIN = 'map_colours';

    /** The colour twin of a measured map (made and handed to the queue when it does not exist yet). Null for any other file. */
    public function for(ModelFile $map, ?AnonymousSession $session, ?User $user): ?ModelFile
    {
        if (! self::offered($map)) {
            return null;
        }
        $twin = self::twinOf($map);
        if ($twin) {
            return $twin;
        }
        $project = self::projectPath($map);
        $uuid = (string) Str::uuid();
        $rel = 'files/'.$uuid.'/original.3mf';
        $abs = Storage::disk(ModelFile::DISK)->path($rel);
        File::ensureDirectoryExists(dirname($abs));
        File::copy($project, $abs);
        $notes = (array) ($map->tool_params['notes'] ?? []);
        $file = ModelFile::create([
            'uuid' => $uuid, 'owner_user_id' => $user?->id ?? $map->owner_user_id, 'anonymous_session_id' => $user ? null : ($session?->id ?? $map->anonymous_session_id),
            'original_name' => preg_replace('/\.stl$/i', '', (string) $map->original_name).'-barvy.3mf', 'ext' => '3mf', 'mime' => 'model/3mf',
            'size_bytes' => (int) filesize($abs), 'sha256' => (string) hash_file('sha256', $abs), 'storage_path' => $rel,
            'origin' => self::ORIGIN, 'origin_ref' => $map->uuid, 'status' => ModelFile::STATUS_UPLOADED,
            'tool_params' => ['map' => $map->uuid, 'notes' => array_intersect_key($notes, array_flip(['method', 'print', 'scale', 'detail']))],
        ]);
        $map->forceFill(['tool_params' => ['colour_file' => $uuid] + (array) $map->tool_params])->save();
        ProcessModelFile::dispatch($file->id);

        return $file;
    }

    /** A single measured map with its colour project on disk (a composition's tiles go their own way, MapVillage). */
    public static function offered(?ModelFile $map): bool
    {
        return MapBuilder::isMeasured($map) && $map->origin === 'tool' && empty($map->tool_params['notes']['tiles']) && $map->isReady() && is_file(self::projectPath($map));
    }

    /** The colour twin already made of a map, unless it failed. */
    public static function twinOf(ModelFile $map): ?ModelFile
    {
        $uuid = $map->tool_params['colour_file'] ?? null;
        $twin = is_string($uuid) ? ModelFile::where('uuid', $uuid)->first() : null;

        return $twin && ! in_array($twin->status, [ModelFile::STATUS_FAILED, ModelFile::STATUS_DELETED], true) ? $twin : null;
    }

    private static function projectPath(ModelFile $map): string
    {
        return Storage::disk(ModelFile::DISK)->path($map->storage_path).'.design.3mf';
    }
}
