<?php

use App\Domain\Tools\MapCuzk;

/*
 * The map tool's faithful model of a place (/tools/map, type "place", docs/W.md section 10): heights, the aerial
 * photograph and outlines from the Czech state survey (ČÚZK, CC BY 4.0), monuments from a library of generated models.
 */
return [
    // where the measurements of a place come from (App\Domain\Tools\MapProvider), in the order they are asked: the first
    // one that covers the point serves it. Another country = another class here; the model builder stays as it is.
    'providers' => [
        MapCuzk::class,
    ],
    // a map made of tiles (the whole village, a rectangle; docs/W.md sections 11–12): offered only once the inquiry → offer
    // flow for such orders exists (the owner, 5 Dec 2026). Off = the page offers one window only, its texts do not promise
    // tiles and the API refuses a composition (preview, build, tiles quote and order answer 404).
    'compositions' => (bool) env('MAP_COMPOSITIONS', false),

    // seconds of building after which a composition hands the rest to a new job at the end of the queue (App\Jobs\BuildMap):
    // a village of 72 tiles takes longer than one job may (1 500 s), and other people's files wait in the same queue
    'chunk_seconds' => (int) env('MAP_CHUNK_SECONDS', 420),
    // a map printed in its colours (App\Domain\Tools\MapColours): the tops of the part "roads" are ironed (Orca's
    // ironing_type "top" on that part alone, with the profile's flow, spacing and speed); every other part and every other
    // file stays as its profile says. Measured on Plzeň 500 m / 180 mm (Orca 2.5, 0.2 mm): 9 h 26 min → 9 h 39 min
    'ironing_roads' => (bool) env('MAP_IRON_ROADS', true),
    'measured' => [
        // off = a place is built from OpenStreetMap everywhere, as outside Czechia
        'enabled' => (bool) env('MAP_MEASURED', true),
        // the detail of the topographic map (ZABAGED®, docs/W.md section 15): streams, roads by their class and railways at
        // widths a 0.4 mm nozzle prints at any scale, field tracks and footpaths as a thinner part of their own.
        // Off = the lines as rounds 1 to 4 drew them, no paths, no railways, nothing more is asked of the survey
        'detail' => (bool) env('MAP_MEASURED_DETAIL', true),
        // the kinds of land told apart by height instead of colour: mm between two neighbouring levels (0.2 = one layer,
        // 0.4 = two); 0 = off (a field keeps its own colour). All of it prints in the ground's colour
        'land_step' => (float) env('MAP_LAND_STEP', 0),
        // sheds and cottages no register knows are found by their measured height (2.1 to 6 m, 6 to 80 m2, not green in
        // the photograph, a compact rectangle with a smooth top) and built as houses; false = registered buildings only
        'sheds' => (bool) env('MAP_MEASURED_SHEDS', true),
        // pipelines above the ground and bridges of the topographic map, footbridges found by their measured height; what
        // is carried over water lies level from bank to bank. false = a line over water follows the measured ground
        'spans' => (bool) env('MAP_MEASURED_SPANS', true),
        // which way goes over and an open passage under it (docs/W.md section 15, "Otevřené mosty"): a way the measured
        // surface carries metres over the ground is a deck of its own, a slab with the ground, the lower way or the river
        // running through under it; a long opening gets piers and fins to snap off. false = the solid spans above, as before
        // (a tile of a composition always keeps them). Needs `spans`
        'open_spans' => (bool) env('MAP_MEASURED_OPEN_SPANS', true),
        // a proposal (the owner, 13 Dec 2026: "u mapy nad 500 m se detaily tisknou docela špatně"; docs/W.md section 16,
        // "Zjednodušení podle měřítka"): the map is generalised by the metres one millimetre of the print stands for
        // (map_measured.py GEN). Up to 3 m a mm (500 m on 180 mm) nothing changes; up to 9 m a mm (1 to 1.5 km on 180 mm)
        // houses closer than a printable gap are blocks, sheds go, woods are one canopy, yard stubs and short paths go,
        // no fences; above it built-up blocks, main roads, rail, woods and water only. false = every map as detailed as ever
        'generalise' => (bool) env('MAP_MEASURED_GENERALISE', false),
        // the level of each kind of land (times the step above the plain ground): field, meadow, orchard, garden. What is
        // not named stays plain (woods). The owner, 10 Dec 2026: a field lies lowest, a meadow, a garden and an orchard are
        // one level of grass; a garden is told by its fence, an orchard by its trees
        'land_levels' => ['field' => 0, 'meadow' => 1, 'orchard' => 1, 'garden' => 1],
        // mm a garden's fence stands above its grass (a ridge 1.2 mm wide along the garden's outline, in the ground's
        // colour); 0 = no fence. Drawn only with land_step on
        'land_fence' => (float) env('MAP_LAND_FENCE', 0.6),
        // mm the furrows of a field stand above it (ridges 1.8 mm apart along the field's longer side); 0 = a plain field
        'land_furrow' => (float) env('MAP_LAND_FURROW', 0.2),
        // tools of the printer the colour project is written for: parts with the closest colours share a filament until
        // they fit (map_measured.py SHARE); 0 = a filament for every part
        'tools' => (int) env('MAP_TOOLS', 0),
    ],
    'monuments' => [
        // landmarks with a Wikidata item and a photo get a model of their own (Commons photo → Gemini clay picture →
        // Tripo geometry, 40 credits), made once and kept in storage/app/maps/monuments/<Wikidata id>
        'enabled' => (bool) env('MAP_MONUMENTS', true),
        // new models one map may ask for (the most notable first); the rest keep their measured roofs
        'per_map' => (int) env('MAP_MONUMENTS_PER_MAP', 2),
        // new models a day for the whole site (a cost ceiling: 40 credits each); 0 = only the library is used
        'per_day' => (int) env('MAP_MONUMENTS_PER_DAY', 6),
        // nothing smaller on the plate than this (mm, the longer of its length and height) gets a model of its own (a wayside
        // cross of 6 m is 2 mm at 1 : 2 800); docs/W.md section 22
        'least_mm' => (float) env('MAP_MONUMENTS_LEAST_MM', 5),
        // dominants a map may look for a further photograph for when Wikidata's may not be reworked (free public APIs only)
        'search_most' => (int) env('MAP_MONUMENTS_SEARCH_MOST', 4),
        // seconds one map waits for its new models; a model that comes later is kept for the next map of the place
        'wait' => (int) env('MAP_MONUMENTS_WAIT', 420),
        // a landmark whose model failed is not tried again for this many days
        'retry_days' => (int) env('MAP_MONUMENTS_RETRY_DAYS', 14),
        // the picture model that draws the clay model (GeminiImage on feature/photo-prep reads the same key of config/ai.php)
        'image_model' => env('GEMINI_IMAGE_MODEL', 'gemini-2.5-flash-image'),
    ],
];
