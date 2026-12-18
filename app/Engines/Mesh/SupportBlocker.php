<?php

namespace App\Engines\Mesh;

use App\Engines\Exceptions\EngineException;

/**
 * An Orca support blocker over the base of a figure, written into the 3MF the farm slices (docs/AX.md §24; F26-000246, 6 Dec 2026:
 * tree supports grew from the bed round the trophy's base up to the rider, and small ones stuck under the raised letters of its front).
 *
 * Every object of the project that the build places becomes the volume of an object of its own together with a box from below the
 * bed up to a little under the base's top, as wide as the base and a small margin (3MF components, the box a part of subtype
 * `support_blocker` in Metadata/model_settings.config, the way Orca and Bambu Studio write a modifier volume). The slicer then builds
 * no support inside the box: nothing on the side walls of the base, under its cap or its lettering. Outside it the trees of the figure
 * go to the bed where they can reach it and stand on the base's top only where they cannot (support_on_build_plate_only off,
 * PrepareFarmOrder): "combined supports", Roman 9 Dec 2026 after F26-000253 – the feet of trees on the top left oval marks there, and
 * until then the box reached as far beyond the whole model as the figure was tall, so every tree stood on the top. The painting of the
 * figure stays on its mesh (Orca reads it per volume), its filament is the object's.
 *
 * The box is measured on the mesh itself, in the object's own coordinates (the build's transform, scale and copies included, applies to
 * it as to the figure): its lowest point and the extent of the base (the vertices under its top).
 */
final class SupportBlocker
{
    /**
     * How far the box reaches beyond the base by default, mm of the model (farm.support_blocker_margin_mm): the walls and the cap stay
     * free and a trunk passes the base this far off at least (Orca keeps only 0.35 mm). Until 9 Dec 2026 the box reached beyond the whole
     * model by at least 15 mm and the figure's height (docs/AX.md §24, §25).
     */
    public const MARGIN_MM = 3.0;

    /** How far under the base's top the box ends: the supports of the figure stand on the top, the letters' upper edges below it. */
    public const TOP_GAP_MM = 0.6;

    /** The vertices of the base are those this far under its top at least (the figure sinks into the top by up to ~0.6 mm). */
    private const BASE_BAND_MM = 1.0;

    /**
     * Adds the blocker to every placed object of the project. `$baseTop` is the height of the base above the object's lowest point in
     * the object's units. Returns the box per object id ([x0, y0, z0, x1, y1, z1]), [] when there was nothing to block.
     *
     * @return array<int, list<float>>
     */
    public static function add(string $project, float $baseTop, float $margin = self::MARGIN_MM): array
    {
        if ($baseTop <= self::TOP_GAP_MM + 0.5) {
            return [];
        }
        $zip = new \ZipArchive;
        if ($zip->open($project) !== true) {
            throw new EngineException('Cannot open '.$project);
        }
        $model = (string) $zip->getFromName('3D/3dmodel.model');
        $config = (string) $zip->getFromName('Metadata/model_settings.config');
        if ($model === '' || str_contains($model, '<components>')) {
            $zip->close();

            return [];   // objects made of components already (parts on parts): left as they are
        }
        $ids = [];
        preg_match_all('/<object\b[^>]*\bid="(\d+)"[^>]*>\s*<mesh>/', $model, $m);
        foreach ($m[1] as $id) {
            $ids[] = (int) $id;
        }
        if (! $ids) {
            $zip->close();

            return [];
        }
        $next = max(array_map('intval', preg_match_all('/<object\b[^>]*\bid="(\d+)"/', $model, $all) ? $all[1] : [0])) + 1;
        $boxes = [];
        $resources = '';
        $wrappers = [];
        foreach ($ids as $id) {
            $box = self::box($model, $id, $baseTop, $margin);
            if ($box === null) {
                continue;
            }
            $boxes[$id] = $box;
            $blocker = $next++;
            $resources .= '<object id="'.$blocker.'" name="support_blocker" type="model">'.self::boxMesh($box).'</object>';
            $wrappers[$id] = ['blocker' => $blocker, 'items' => []];
        }
        if (! $boxes) {
            $zip->close();

            return [];
        }
        // one object per build item (an object of its own per copy, as ThreeMfWriter writes parts on parts): the figure and the box
        $build = preg_replace_callback('/<item\b([^>]*)\bobjectid="(\d+)"([^>]*)\/>/', function (array $i) use (&$wrappers, &$next, &$resources): string {
            $id = (int) $i[2];
            if (! isset($wrappers[$id])) {
                return $i[0];
            }
            $whole = $next++;
            $resources .= '<object id="'.$whole.'" type="model"><components><component objectid="'.$id.'"/><component objectid="'.$wrappers[$id]['blocker'].'"/></components></object>';
            $wrappers[$id]['items'][] = $whole;

            return '<item'.$i[1].'objectid="'.$whole.'"'.$i[3].'/>';
        }, $model);
        $model = preg_replace('/<\/resources>/', $resources.'</resources>', (string) $build, 1);

        // the settings: each whole object with the figure as its normal part (its name, filament and own settings) and the box as the blocker
        $parts = [];
        foreach (array_keys($wrappers) as $id) {
            $own = preg_match('/<object id="'.$id.'">(.*?)<\/object>/s', $config, $o) ? $o[1] : '<metadata key="name" value="model"/><metadata key="extruder" value="1"/>';
            $parts[$id] = $own;
            $config = (string) preg_replace('/<object id="'.$id.'">.*?<\/object>/s', '', $config);
        }
        $add = '';
        foreach ($wrappers as $id => $w) {
            $name = preg_match('/<metadata key="name" value="([^"]*)"/', $parts[$id], $n) ? $n[1] : 'model';
            $extruder = preg_match('/<metadata key="extruder" value="(\d+)"/', $parts[$id], $e) ? $e[1] : '1';
            foreach ($w['items'] as $whole) {
                $add .= '<object id="'.$whole.'"><metadata key="name" value="'.$name.'"/><metadata key="extruder" value="'.$extruder.'"/>'
                    .'<part id="'.$id.'" subtype="normal_part">'.$parts[$id].'</part>'
                    .'<part id="'.$w['blocker'].'" subtype="support_blocker"><metadata key="name" value="support_blocker"/><metadata key="extruder" value="'.$extruder.'"/></part></object>';
            }
        }
        $config = $config !== '' && str_contains($config, '</config>') ? str_replace('</config>', $add.'</config>', $config)
            : '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<config>'.$add.'</config>';
        $zip->addFromString('3D/3dmodel.model', $model);
        $zip->addFromString('Metadata/model_settings.config', $config);
        $zip->close();

        return $boxes;
    }

    /**
     * The box of one mesh object: the extent of the base in X and Y (its vertices under the top) and the margin, from under the bed to
     * under the base's top. Null when the mesh has no vertex under the top (no base there).
     *
     * @return list<float>|null
     */
    private static function box(string $model, int $id, float $baseTop, float $margin): ?array
    {
        // found with strpos: a figure's vertices are megabytes of XML, more than a lazy pattern may backtrack over
        if (! preg_match('/<object\b[^>]*\bid="'.$id.'"[^>]*>\s*<mesh>/', $model, $head, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $from = strpos($model, '<vertices>', (int) $head[0][1]);
        $to = $from === false ? false : strpos($model, '</vertices>', $from);
        if ($to === false) {
            return null;
        }
        preg_match_all('/<vertex\b[^>]*\bx="([^"]+)"[^>]*\by="([^"]+)"[^>]*\bz="([^"]+)"/', substr($model, $from, $to - $from), $pts, PREG_SET_ORDER);
        if (! $pts) {
            return null;
        }
        $zmin = INF;
        foreach ($pts as $p) {
            $zmin = min($zmin, (float) $p[3]);
        }
        $limit = $zmin + $baseTop - self::BASE_BAND_MM;
        $lo = [INF, INF];
        $hi = [-INF, -INF];
        $base = false;
        foreach ($pts as $p) {
            if ((float) $p[3] > $limit) {
                continue;   // the figure: outside the box, so its trees may reach the bed beside the base
            }
            $base = true;
            $lo = [min($lo[0], (float) $p[1]), min($lo[1], (float) $p[2])];
            $hi = [max($hi[0], (float) $p[1]), max($hi[1], (float) $p[2])];
        }
        if (! $base) {
            return null;
        }
        $o = max(0.0, $margin);

        return [round($lo[0] - $o, 3), round($lo[1] - $o, 3), round($zmin - 1.0, 3), round($hi[0] + $o, 3), round($hi[1] + $o, 3), round($zmin + $baseTop - self::TOP_GAP_MM, 3)];
    }

    /** A closed box as a 3MF mesh (outward normals). */
    private static function boxMesh(array $b): string
    {
        [$x0, $y0, $z0, $x1, $y1, $z1] = $b;
        $v = [[$x0, $y0, $z0], [$x1, $y0, $z0], [$x1, $y1, $z0], [$x0, $y1, $z0], [$x0, $y0, $z1], [$x1, $y0, $z1], [$x1, $y1, $z1], [$x0, $y1, $z1]];
        $t = [[0, 2, 1], [0, 3, 2], [4, 5, 6], [4, 6, 7], [0, 1, 5], [0, 5, 4], [1, 2, 6], [1, 6, 5], [2, 3, 7], [2, 7, 6], [3, 0, 4], [3, 4, 7]];
        $f = fn (float $n) => rtrim(rtrim(sprintf('%.4f', $n), '0'), '.');

        return '<mesh><vertices>'.implode('', array_map(fn ($p) => '<vertex x="'.$f($p[0]).'" y="'.$f($p[1]).'" z="'.$f($p[2]).'"/>', $v)).'</vertices>'
            .'<triangles>'.implode('', array_map(fn ($tr) => '<triangle v1="'.$tr[0].'" v2="'.$tr[1].'" v3="'.$tr[2].'"/>', $t)).'</triangles></mesh>';
    }
}
