<?php

namespace App\Domain\Tools;

use App\Domain\Generation\ModelNormalizer;
use App\Domain\Generation\PedestalChanger;
use App\Models\ModelFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A trophy from a figure that was not generated from a photo here (/tools/trophy, docs/AX.md): one of our ready-made figures
 * (TrophyGallery) or the customer's own model. The figure is closed and set to its height, a base with a name goes under it
 * (the same engine path as a generated figure: mesh_tool.py normalize with a pedestal), and its parts are told for the colours
 * (gold figure, black base, gold name: ModelPainter::auto). No generator is called. The closed figure stays beside the file
 * (source.stl) so another base, another name or another height is a few seconds of geometry (remake).
 */
final class TrophyMaker
{
    public const ORIGIN_REF = 'trophy';

    /** Bases of a figure that is not an animal; the page offers them in this order, the plaque with the name first. */
    public const TYPES = ['plaque', 'round', 'square', 'hexagon', 'column', 'none'];

    public const MIN_MM = 80;

    public const MAX_MM = 200;

    public const DEFAULT_MM = 120;

    public function __construct(private readonly ModelNormalizer $normalizer) {}

    /** The customer's wishes cleaned to what the engine takes. */
    public static function clean(array $o): array
    {
        $type = in_array($o['pedestal'] ?? null, self::TYPES, true) ? (string) $o['pedestal'] : 'plaque';
        $target = (float) max(self::MIN_MM, min(self::MAX_MM, is_numeric($o['target_mm'] ?? null) ? (float) $o['target_mm'] : self::DEFAULT_MM));
        $range = PedestalChanger::heightRange(false, $type, $target);
        $high = null;
        if ($range !== null && is_numeric($o['pedestal_h'] ?? null) && (float) $o['pedestal_h'] > 0) {
            $high = round(min((float) PedestalChanger::HEIGHT_MAX, max($range['min'], (float) $o['pedestal_h'])), 1);
        }
        $lowpoly = ($o['style'] ?? 'lowpoly') === 'lowpoly';

        return [
            'pedestal' => $type, 'target_mm' => $target, 'pedestal_h' => $high,
            'name' => $type === 'plaque' ? mb_substr(trim((string) ($o['name'] ?? '')), 0, 24) : '',
            'dedication' => $type === 'plaque' ? mb_substr(trim((string) ($o['dedication'] ?? '')), 0, 40) : '',
            // a wider face for a longer name or a series (TrophySeries::plan); nothing = what the figure's footprint gives
            'plaque_w' => $type === 'plaque' && is_numeric($o['plaque_w'] ?? null) && (float) $o['plaque_w'] > 0 ? round(min(TrophySeries::FACE_MAX_MM, max(30.0, (float) $o['plaque_w'])), 1) : null,
            'style' => $lowpoly ? 'lowpoly' : 'smooth',
            'faces' => $lowpoly ? max(PedestalChanger::FACES_MIN, min(PedestalChanger::FACES_MAX, (int) ($o['faces'] ?? PedestalChanger::FACES_DEFAULT))) : null,
        ];
    }

    /** @param  array{owner_user_id: ?int, anonymous_session_id: ?int}  $owner */
    public function fromGallery(string $key, array $owner, array $options): ModelFile
    {
        $stl = TrophyGallery::stlPath($key) ?? throw new \InvalidArgumentException('unknown figure');

        return $this->build($stl, $owner, $options, ['figure' => $key]);
    }

    /** The customer's own model (an upload already normalised to an STL by the upload pipeline). */
    public function fromFile(ModelFile $upload, array $options): ModelFile
    {
        $stl = $upload->absoluteStlPath();
        if (! $stl || ! is_file($stl)) {
            throw new \RuntimeException('trophy_failed');
        }

        return $this->build($stl, ['owner_user_id' => $upload->owner_user_id, 'anonymous_session_id' => $upload->anonymous_session_id], $options, ['figure' => 'upload', 'upload' => $upload->uuid]);
    }

    /** Whether this file is a trophy made here (it has its closed figure beside it). */
    public static function isMade(?ModelFile $f): bool
    {
        return $f !== null && $f->origin === 'tool' && $f->origin_ref === self::ORIGIN_REF && is_array($f->tool_params['trophy'] ?? null);
    }

    /** What the file was made with (the options as cleaned) and where the figure came from. */
    public static function state(ModelFile $f): array
    {
        return (array) ($f->tool_params['trophy'] ?? []);
    }

    /** Another base, name or height for a trophy made here: from the figure kept beside it, no new upload needed. */
    public function remake(ModelFile $f, array $options): ModelFile
    {
        if (! self::isMade($f)) {
            throw new \InvalidArgumentException('not a trophy');
        }
        $source = dirname(Storage::disk(ModelFile::DISK)->path($f->storage_path)).'/source.stl';
        if (! is_file($source)) {
            throw new \RuntimeException('trophy_failed');
        }
        $was = self::state($f);

        return $this->build($source, ['owner_user_id' => $f->owner_user_id, 'anonymous_session_id' => $f->anonymous_session_id], $options + ['target_mm' => $was['target_mm'] ?? self::DEFAULT_MM], array_intersect_key($was, array_flip(['figure', 'upload'])));
    }

    private function build(string $sourceStl, array $owner, array $options, array $meta): ModelFile
    {
        $o = self::clean($options);
        $disk = Storage::disk(ModelFile::DISK);
        $uuid = (string) Str::uuid();
        $rel = 'files/'.$uuid.'/original.stl';
        $abs = $disk->path($rel);
        File::ensureDirectoryExists(dirname($abs));
        $newSource = dirname($abs).'/source.stl';
        try {
            $this->normalizer->toPrintableStl($sourceStl, $abs, $o['target_mm'], false, ['pedestal', 'solid'], array_filter([
                'pedestal' => $o['pedestal'], 'name' => $o['name'] ?: null, 'dedication' => $o['dedication'] ?: null,
                // the size is the height of the figure, the base comes on top of it (as for a generated figure)
                'height' => true, 'ped_h' => $o['pedestal_h'], 'plaque_w' => $o['plaque_w'], 'source_out' => $newSource,
                // a trophy's plinth reaches beyond the figure's whole footprint (mesh_tool pedestal_mesh: a ball on a plaque a third its width hid it)
                'trophy' => true,
                'style' => $o['style'] === 'lowpoly' ? 'lowpoly' : null, 'faces' => $o['faces'],
                'parts' => config('engines.paint.auto', true) ? true : null,
            ]));
        } catch (\Throwable $e) {
            File::deleteDirectory(dirname($abs));
            throw new \RuntimeException('trophy_failed', 0, $e);
        }
        $report = $this->normalizer->report;
        if (! is_file($abs) || ! is_file($newSource)) {
            File::deleteDirectory(dirname($abs));
            throw new \RuntimeException('trophy_failed');
        }
        $name = ($meta['figure'] ?? 'trophy') === 'upload' ? 'trophy' : (string) $meta['figure'];
        $measured = array_intersect_key($report, array_flip(['pedestal_h_mm', 'pedestal_auto_mm', 'lowpoly_faces', 'lowpoly_error', 'base_grown_for_stability', 'text_cap_mm', 'text_width_mm', 'face_width_mm']));
        $new = ModelFile::create([
            'uuid' => $uuid, 'owner_user_id' => $owner['owner_user_id'], 'anonymous_session_id' => $owner['anonymous_session_id'],
            'original_name' => $name.'.stl', 'ext' => 'stl', 'mime' => 'model/stl', 'size_bytes' => filesize($abs), 'sha256' => hash_file('sha256', $abs),
            'storage_path' => $rel, 'origin' => 'tool', 'origin_ref' => self::ORIGIN_REF, 'status' => ModelFile::STATUS_UPLOADED,
            'tool_params' => ['trophy' => $o + $meta, 'pedestal' => $o['pedestal'], 'name' => $o['name'], 'dedication' => $o['dedication'], 'pedestal_h' => $o['pedestal_h']]
                + $measured + ($o['style'] === 'lowpoly' ? ['lowpoly' => true] : []),
        ]);
        ModelPainter::process($new, $report);

        return $new;
    }
}
