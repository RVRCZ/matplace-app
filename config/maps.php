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
    'measured' => [
        // off = a place is built from OpenStreetMap everywhere, as outside Czechia
        'enabled' => (bool) env('MAP_MEASURED', true),
    ],
    'monuments' => [
        // landmarks with a Wikidata item and a photo get a model of their own (Commons photo → Gemini clay picture →
        // Tripo geometry, 40 credits), made once and kept in storage/app/maps/monuments/<Wikidata id>
        'enabled' => (bool) env('MAP_MONUMENTS', true),
        // new models one map may ask for (the most notable first); the rest keep their measured roofs
        'per_map' => (int) env('MAP_MONUMENTS_PER_MAP', 2),
        // new models a day for the whole site (a cost ceiling: 40 credits each); 0 = only the library is used
        'per_day' => (int) env('MAP_MONUMENTS_PER_DAY', 6),
        // seconds one map waits for its new models; a model that comes later is kept for the next map of the place
        'wait' => (int) env('MAP_MONUMENTS_WAIT', 420),
        // a landmark whose model failed is not tried again for this many days
        'retry_days' => (int) env('MAP_MONUMENTS_RETRY_DAYS', 14),
        // the picture model that draws the clay model (GeminiImage on feature/photo-prep reads the same key of config/ai.php)
        'image_model' => env('GEMINI_IMAGE_MODEL', 'gemini-2.5-flash-image'),
    ],
];
