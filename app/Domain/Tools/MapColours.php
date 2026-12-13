<?php

namespace App\Domain\Tools;

use App\Domain\Farm\Palette;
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

    /** The map's parts that never share a spool (Roman, 6 Dec 2026): roads, paved ground and paths each in a colour of its own. */
    public const OWN = ['roads', 'paved', 'paths'];

    /** Which of OWN a part of a map in colours is, by its colour in the design (MapBuilder::DESIGN); null for the others. */
    public static function ownPart(?string $hex): ?string
    {
        foreach (self::OWN as $part) {
            if ($hex !== null && strtolower($hex) === strtolower(MapBuilder::DESIGN[$part])) {
                return $part;
            }
        }

        return null;
    }

    /**
     * The spools picked for the parts of a map in colours, with roads, paved ground and paths never on one spool: the nearest
     * spool to each part's colour gave two of them the same one (order 666, 6 Dec 2026: paved and paths both white), so the
     * later part (the parts go largest first) takes the next nearest spool no other of them has, a spool no part has at all
     * first. A part without a pick prints from the first colour (`$first`).
     *
     * @param  array<string, string|null>  $partHex  part → its colour in the design, every part of the order (the first included)
     * @param  array<string, int>  $picks  part → colour id (0 or none = the first colour)
     * @param  array<int, string>  $spools  colour id → hex, the machine's spools (the first colour included)
     * @return array{0: array<string, int>, 1: list<string>} the picks, and the parts moved to another spool
     */
    public static function separate(array $partHex, array $picks, array $spools, int $first): array
    {
        $taken = [];   // spools of the own parts so far
        $moved = [];
        $of = fn (string $part): int => (int) ($picks[$part] ?? 0) ?: $first;
        foreach ($partHex as $part => $hex) {
            if (self::ownPart($hex) === null) {
                continue;
            }
            $spool = $of($part);
            if (in_array($spool, $taken, true)) {
                $used = array_map($of, array_keys($partHex));
                $free = array_filter(array_keys($spools), fn (int $id) => ! in_array($id, $taken, true));
                usort($free, fn (int $a, int $b) => [in_array($a, $used, true), Palette::distance($spools[$a], (string) $hex)] <=> [in_array($b, $used, true), Palette::distance($spools[$b], (string) $hex)]);
                if ($free) {
                    $spool = (int) $free[0];
                    $picks[$part] = $spool;
                    $moved[] = $part;
                }
            }
            $taken[] = $spool;
        }

        return [$picks, $moved];
    }

    /** A single measured map with its colour project on disk (a composition's tiles go their own way, MapVillage). */
    public static function offered(?ModelFile $map): bool
    {
        return MapBuilder::isMeasured($map) && $map->origin === 'tool' && empty($map->tool_params['notes']['tiles']) && $map->isReady() && is_file(self::projectPath($map));
    }

    /** The map a colour file was made of (its one-colour solid: the plastic and the outlines the price counts), if still there. */
    public static function sourceOf(ModelFile $colour): ?ModelFile
    {
        $uuid = $colour->tool_params['map'] ?? $colour->origin_ref;
        $map = is_string($uuid) && $uuid !== '' ? ModelFile::where('uuid', $uuid)->first() : null;

        return $map && MapBuilder::isMeasured($map) && $map->volume_mm3 ? $map : null;
    }

    /** The colour twin already made of a map, unless it failed. */
    public static function twinOf(ModelFile $map): ?ModelFile
    {
        $uuid = $map->tool_params['colour_file'] ?? null;
        $twin = is_string($uuid) ? ModelFile::where('uuid', $uuid)->first() : null;

        return $twin && ! in_array($twin->status, [ModelFile::STATUS_FAILED, ModelFile::STATUS_DELETED], true) ? $twin : null;
    }

    /**
     * Print settings of single parts of a map in its colours, by the part's name in the colour project (Orca keeps a
     * part's own settings in Metadata/model_settings.config; colors_tool.py repaint writes them): the tops of the roads
     * are ironed (Roman, 13 Dec 2026, after the print F26-000259 whose roads came out rough: "žehlení na silnicích ano"),
     * with the profile's ironing flow, spacing and speed. Nothing else is: a railway is dashes 1.8 mm long and a footpath
     * a line 0.9 mm wide, the iron has nothing to smooth there. Off with `maps.ironing_roads` (MAP_IRON_ROADS).
     *
     * @return array<string, array<string, string>>
     */
    public static function partSettings(ModelFile $file): array
    {
        return $file->origin === self::ORIGIN && config('maps.ironing_roads', true) ? ['roads' => ['ironing_type' => 'top']] : [];
    }

    private static function projectPath(ModelFile $map): string
    {
        return Storage::disk(ModelFile::DISK)->path($map->storage_path).'.design.3mf';
    }
}
