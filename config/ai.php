<?php

/*
 * AI providers and daily quotas. Everything for customers is free; expensive calls are limited by count per day.
 */
return [
    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY', ''),
        'vision_model' => env('ANTHROPIC_VISION_MODEL', 'claude-haiku-4-5-20251001'),
        // the check of an uploaded photo (VisionDescriber::moderate) alone; empty = vision_model
        'moderate_model' => env('ANTHROPIC_MODERATE_MODEL', 'claude-haiku-5-5'),
        'timeout' => 45,
        // farm: judging photos of printed test objects (few calls, accuracy matters more than price)
        'inspect_model' => env('ANTHROPIC_INSPECT_MODEL', 'claude-opus-5'),
        'inspect_effort' => env('ANTHROPIC_INSPECT_EFFORT', 'high'),
        'inspect_timeout' => 300,
        // "how do I print this?" for a model in the calculator
        'advise_model' => env('ANTHROPIC_ADVISE_MODEL', 'claude-opus-5'),
        'advise_effort' => env('ANTHROPIC_ADVISE_EFFORT', 'medium'),
        // descriptions of models in cs / en / es (designer cards, the inspiration catalogue)
        'translate_model' => env('ANTHROPIC_TRANSLATE_MODEL', 'claude-opus-5-5'),
        'translate_effort' => env('ANTHROPIC_TRANSLATE_EFFORT', 'low'),
        // the admin's helper: categories of models, texts for posts and descriptions, drafts of e-mails, themes of collections
        'assistant_model' => env('ANTHROPIC_ASSISTANT_MODEL', 'claude-opus-5-5'),
        'assistant_effort' => env('ANTHROPIC_ASSISTANT_EFFORT', 'low'),
        // a cheaper model for one kind of the assistant's work (empty = assistant_model); classifying 8 000 catalogue models adds up
        // the designer of the tool pages (a wish in words → the values of the form) understands vague wishes fast and cheaply on a Sonnet
        // the filament card from an e-shop page (TODO #71, docs/AL.md §21): one page with up to 8 pictures, a Sonnet reads it for crowns
        // the home page's router (TODO #78, docs/AN.md §22): a photo and a few words → a tool, a shape or a person; a visitor waits for it, so 20 s at most
        'kind_models' => ['classify' => env('ANTHROPIC_CLASSIFY_MODEL'), 'design' => env('ANTHROPIC_DESIGN_MODEL', 'claude-sonnet-5-5'), 'filament' => env('ANTHROPIC_FILAMENT_MODEL', 'claude-sonnet-5-5'), 'intake' => env('ANTHROPIC_INTAKE_MODEL', 'claude-sonnet-5-5'),
            // the parametric designer (OpenSCAD scripts, docs/AV.md): a script of a few hundred lines, so a longer wait than the router's
            'designer' => env('ANTHROPIC_DESIGNER_MODEL', 'claude-sonnet-5-5'),
            // demands seen in groups (docs/AY.md): reading a post, the router's own question for it, the words of a reply
            'demand_read' => env('ANTHROPIC_DEMAND_MODEL', 'claude-sonnet-5-5'), 'demand_route' => env('ANTHROPIC_DEMAND_MODEL', 'claude-sonnet-5-5'),
            'demand_reply' => env('ANTHROPIC_DEMAND_MODEL', 'claude-sonnet-5-5'),
            // Maty (docs/AN.md §30): the talk on the pet statue page and its order, the second opinion on a refused photo (the same
            // model unless it is given its own), the weekly digest of the talks (run from the schedule, nobody waits for it)
            'maty' => env('ANTHROPIC_MATY_MODEL', 'claude-opus-5-5'), 'maty_photo' => env('ANTHROPIC_MATY_PHOTO_MODEL', env('ANTHROPIC_MATY_MODEL', 'claude-opus-5-5')),
            'maty_digest' => env('ANTHROPIC_MATY_DIGEST_MODEL', 'claude-fable-5-2')],
        // a kind that does not run at assistant_effort: Opus 5.5 cannot switch thinking off, effort is its only control and has to be sent
        'kind_efforts' => ['maty' => env('ANTHROPIC_MATY_EFFORT', 'medium'), 'maty_photo' => env('ANTHROPIC_MATY_PHOTO_EFFORT', 'medium'), 'maty_digest' => env('ANTHROPIC_MATY_DIGEST_EFFORT', 'high')],
        // "fast" = the fast mode of Opus 5.5 for Maty's talk (twice the price, docs/AN.md §30.9); anything else = standard speed
        'kind_speeds' => ['maty' => env('ANTHROPIC_MATY_SPEED')],
        'kind_timeouts' => ['intake' => (int) env('ANTHROPIC_INTAKE_TIMEOUT', 20), 'designer' => (int) env('ANTHROPIC_DESIGNER_TIMEOUT', 90),
            // three calls of one queued job (MakeDemandOffer) must end inside the queue's retry_after (90 s by default)
            'demand_read' => 25, 'demand_route' => 25, 'demand_reply' => 25,
            // a visitor waits for Maty's answer and for the second look at a photo; the digest runs from the schedule
            'maty' => (int) env('ANTHROPIC_MATY_TIMEOUT', 25), 'maty_photo' => (int) env('ANTHROPIC_MATY_PHOTO_TIMEOUT', 40), 'maty_digest' => (int) env('ANTHROPIC_MATY_DIGEST_TIMEOUT', 600)],
    ],

    /*
     * What a call costs, for /admin/ai (App\Support\AiUsage). Language models: USD per million tokens in / out,
     * matched by the beginning of the model id; `call` is a flat USD price per call for services without tokens.
     */
    'prices' => [
        'usd_czk' => (float) env('AI_USD_CZK', 23),
        'models' => [
            'claude-fable' => ['in' => 10.0, 'out' => 50.0],
            'claude-opus-5-5' => ['in' => 4.0, 'out' => 20.0],
            'claude-opus' => ['in' => 5.0, 'out' => 25.0],
            'claude-sonnet' => ['in' => 2.0, 'out' => 10.0],
            'claude-haiku-5-5' => ['in' => 0.10, 'out' => 0.50],   // prompts up to 100K tokens; the first match counts
            'claude-haiku' => ['in' => 1.0, 'out' => 5.0],
            // a redrawn photo (5 credits) and a model in standard geometry (20) come before the plain name: the first match counts
            'tripo-image' => ['in' => 0, 'out' => 0, 'call' => 0.05],
            'tripo-standard' => ['in' => 0, 'out' => 0, 'call' => 0.20],
            'tripo' => ['in' => 0, 'out' => 0, 'call' => 0.40],
            'tripo-standard-tex' => ['in' => 0, 'out' => 0, 'call' => 0.30],  // + standard texture, 10 credits
            'tripo-tex' => ['in' => 0, 'out' => 0, 'call' => 0.50],
            // Meshy, geometry only: 20 credits a task, 25 with the finer geometry. What a credit costs is not in its API
            // documentation: 0.02 USD is an ASSUMPTION until Roman's plan says otherwise (also ai.meshy.credit_cents)
            'meshy-fine' => ['in' => 0, 'out' => 0, 'call' => 0.50],
            'meshy' => ['in' => 0, 'out' => 0, 'call' => 0.40],
            // Gemini text models by tokens, USD per million (a Lite line before its plain one). The 2.5 figures are Google's list
            // prices; the 3.x lines are an ASSUMPTION copied from them (18 Oct 2026, the 2.5 models are closed to new accounts and
            // the API points at gemini-3.8-flash) – check them in the Google AI console and correct here. The picture models of
            // the card photos stay at a flat price per call.
            // the picture model (the clean picture of a photo, docs/X.md §10): a drawn picture is 1 290 output tokens at 30 USD per million
            'gemini-2.5-flash-image' => ['in' => 0.30, 'out' => 30.0],
            'gemini-2.5-flash-lite' => ['in' => 0.10, 'out' => 0.40],
            'gemini-2.5-flash' => ['in' => 0.30, 'out' => 2.50],
            'gemini-3.5-flash-lite' => ['in' => 0.10, 'out' => 0.40],
            'gemini-3.1-flash-lite' => ['in' => 0.10, 'out' => 0.40],
            'gemini-flash-lite' => ['in' => 0.10, 'out' => 0.40],
            'gemini-3.8-flash' => ['in' => 0.30, 'out' => 2.50],
            'gemini-3.5-flash' => ['in' => 0.30, 'out' => 2.50],
            'gemini-flash' => ['in' => 0.30, 'out' => 2.50],
            'gemini' => ['in' => 0, 'out' => 0, 'call' => 0.04],
        ],
    ],

    // Gemini for text: the descriptions of the inspiration catalogue (catalog:enrich, App\Engines\Ai\GeminiText). The 2.5
    // models are closed to accounts made after mid-2026 (HTTP 404 on 18 Oct 2026); gemini-3.8-flash is what the API points
    // at, gemini-3.5-flash-lite the cheaper choice when the texts read well enough
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY', ''),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'text_model' => env('GEMINI_TEXT_MODEL', 'gemini-3.8-flash'),
        // the picture model of the trophy gallery's concepts (scripts/trophy_variants.py) and of the clean picture below
        'image_model' => env('GEMINI_IMAGE_MODEL', 'gemini-2.5-flash-image'),
        // looks at pictures and answers in JSON (who is on the photo, does the model match): empty = text_model
        'vision_model' => env('GEMINI_VISION_MODEL'),
        'timeout' => 90,
    ],
    /*
     * The photo of a pet figurine or of a whole figure before and after the generator (App\Domain\Generation\PhotoPrep,
     * docs/X.md §10; guest order 643, 4 Dec 2026: a living room became straps, a second head and boxes on the back of a
     * statuette). One switch: AI_PHOTO_PREP=false and the config cache rebuilt brings back exactly what was made before.
     *   1. the clean picture: the subject alone and whole on white, drawn of the photo before the model is made
     *   2. the question "who is to be on the statuette" when the photo holds more than one
     *   3. the finished model turned so that the side the photo shows is its front
     *   4. the model compared with the picture: one more generation when it fails, no order when that fails too
     */
    // the customer's own front photo of a statue from a photo, kept this many days for the admin (App\Domain\Generation\KeptPhotos,
    // /admin/farm/passes; Roman 14 Dec 2026); 0 = kept nowhere, and what was kept is deleted by the next matplace:prune
    'photo_keep_days' => (int) env('AI_PHOTO_KEEP_DAYS', 14),
    'photo_prep' => [
        'enabled' => (bool) env('AI_PHOTO_PREP', true),
        // who draws the clean picture: gemini (Google, a second outside processor of the photo), or tripo (the image model
        // of the generator itself, as before: the photo goes to nobody new)
        'cleaner' => env('AI_PHOTO_PREP_CLEANER', 'gemini'),
        // who counts the subjects and compares the model with the picture: gemini | anthropic (the provider of the photo check)
        'vision' => env('AI_PHOTO_PREP_VISION', 'gemini'),
        'anthropic_model' => env('AI_PHOTO_PREP_ANTHROPIC_MODEL'),   // empty = ai.anthropic.vision_model
        // seconds one call may take; a clean picture that is late is given up and the photo goes on as before
        'timeout' => (int) env('AI_PHOTO_PREP_TIMEOUT', 75),
        // a pet photographed from above, head-on or from behind is drawn anew from the pet's own height (PhotoPrep::view,
        // one more cheap look at the photo); false = the picture keeps the side of the photo, as before 13 Dec 2026
        'view' => (bool) env('AI_PHOTO_PREP_VIEW', true),
        // new generations after a model that failed the comparison: one, never more (each costs the credits of a model)
        'retries' => 1,
        // the least match of a coloured model's best side with its picture (front_tool's score: outline + colours); under
        // it the model is made once more (PhotoPrep::weakMatch; Aki, request 620: 0.5, everything good before: 0.67+). 0 = off
        'min_match' => (float) env('AI_PHOTO_PREP_MIN_MATCH', 0.6),
        // the finished bust is looked at from eight sides: two faces, a face at the back or smeared (PhotoPrep::judgeBust)
        'bust_check' => (bool) env('AI_PHOTO_PREP_BUST', true),
        // a comparison nobody answered (Gemini 503 "high demand", request 501, 7 Dec 2026: the cat came out a monster and
        // was offered unchecked) is asked again so many times, this many seconds apart, before the model goes on without it
        'check_tries' => (int) env('AI_PHOTO_PREP_CHECK_TRIES', 3),
        'check_wait' => (int) env('AI_PHOTO_PREP_CHECK_WAIT', 20),
        // a photo that could not be cleaned is cleaned once more after this many seconds; then the customer is told to try
        // again later (Roman, 8 Dec 2026: never a model of the photo as it was sent)
        'reclean_wait' => (int) env('AI_PHOTO_PREP_RECLEAN_WAIT', 60),
    ],
    'daily_limits' => [
        'describe' => (int) env('AI_LIMIT_DESCRIBE', 20),   // photo identifications per visitor per day
        'advise' => (int) env('AI_LIMIT_ADVISE', 10),        // print advice per visitor per day
        'advise_global' => (int) env('AI_LIMIT_ADVISE_GLOBAL', 300), // … for the whole site per day
        'design' => (int) env('AI_LIMIT_DESIGN', 20),        // designs from a description (tool pages) per visitor per day
        'design_global' => (int) env('AI_LIMIT_DESIGN_GLOBAL', 500), // … for the whole site per day
        'generate_guest' => (int) env('AI_LIMIT_GENERATE_GUEST', 1),     // 3D generations per anonymous visitor per day
        'generate_user' => (int) env('AI_LIMIT_GENERATE_USER', 3),       // … per signed-in account per day
        'generate_printer' => (int) env('AI_LIMIT_GENERATE_PRINTER', 15), // … per signed-in printer per day (they prepare models for customers)
        'generate_global' => (int) env('AI_LIMIT_GENERATE_GLOBAL', 100), // hard cap for the whole site per day (cost ceiling)
    ],

    'tripo' => [
        'api_key' => env('TRIPO_API_KEY', ''),
        'base_url' => env('TRIPO_BASE_URL', 'https://openapi.tripo3d.ai'),
        'model' => env('TRIPO_MODEL', 'v3.1-20260211'),
        'face_limit' => (int) env('TRIPO_FACE_LIMIT', 0),
        'geometry_quality' => env('TRIPO_GEOMETRY_QUALITY', 'detailed'),      // detailed = +20 credits, much finer faces and hair
        'texture' => (bool) env('TRIPO_TEXTURE', false),                      // +10 credits; kept in raw.glb only, STL for print has no colours
        'texture_quality' => env('TRIPO_TEXTURE_QUALITY'),                    // null = Tripo's standard; detailed = finer map (same price); extreme = 8K (dearer)
        'image_autofix' => (bool) env('TRIPO_IMAGE_AUTOFIX', true),
        'work_dir' => storage_path('app/generated'),
    ],
    // the photo of a pet or of a person for a bust redrawn as the subject alone (no hand, leash, other people, furniture,
    // background) before the model is made, by Tripo's image model (5 credits): always | never | auto (= with Meshy only).
    // Always since 14 Nov 2026: photos are taken outdoors and in armchairs, and Tripo's own clean-up left a chair back in a bust.
    // the coloured preview (raw.glb) is offered to the browser only up to this many bytes; a detailed textured
    // figure is ~55 MB (22 Nov 2026), so the cap sits at 64 MB until the previews are slimmed server-side
    'glb_preview_max_bytes' => (int) env('AI_GLB_PREVIEW_MAX_BYTES', 15 * 1024 * 1024),

    'clean_photo' => env('AI_CLEAN_PHOTO', 'always'),
    // the picture-upload window of the image tools (charm, coaster, keychain…): a photographed logo redrawn as a flat, straight graphic
    // by the same image model (5 credits a picture), asked by the visitor with a tick. Off until Roman decides (21 Nov 2026).
    'clean_artwork' => (bool) env('AI_CLEAN_ARTWORK', false),
    'artwork_clean' => ['per_visitor' => (int) env('AI_LIMIT_CLEAN_ARTWORK', 10), 'global' => (int) env('AI_LIMIT_CLEAN_ARTWORK_GLOBAL', 200)],
    // false = the miniature and the cartoon figure get the detailed geometry too (best result, 40 instead of 20 credits)
    'smooth_figures_standard' => (bool) env('AI_SMOOTH_FIGURES_STANDARD', false),
    // "describe what it should look like" on the tool pages: for everybody, or (false) for the admin alone, who tries the wishes first
    'design_public' => (bool) env('AI_DESIGN_PUBLIC', false),
    // Meshy, the generator being tried against Tripo (docs/TODO.md #1): ENGINE_GENERATOR=meshy, or `matplace:generator-trial`
    'meshy' => [
        'api_key' => env('MESHY_API_KEY', ''),
        'base_url' => env('MESHY_BASE_URL', 'https://api.meshy.ai'),
        'model' => env('MESHY_MODEL', 'meshy-7.1'),
        'geometry_quality' => env('MESHY_GEOMETRY_QUALITY', 'detailed'),      // detailed = the finer geometry below, 5 credits more
        'detail_resolution' => env('MESHY_DETAIL_RESOLUTION', '2k'),          // 2k | 4k (same price). 4k came back as a hollow shell 0.5 mm thick for a portrait (14 Nov 2026): 2k until that is understood
        'credit_cents' => (float) env('MESHY_CREDIT_CENTS', 2),               // an assumption: see prices.models above
        'work_dir' => storage_path('app/generated'),
    ],
    'default_target_mm' => (int) env('AI_DEFAULT_TARGET_MM', 150),
    // the size the bust / figure page opens with (Roman, 19 Nov 2026: 110 mm; the pet page keeps the default above)
    // the size a pet figurine's page opens at (Roman 9 Dec 2026: 10 cm = the first statue tier, 490 Kč; „soška pejska od 490 Kč“)
    'pet_target_mm' => (int) env('AI_PET_TARGET_MM', 100),
    'bust_target_mm' => (int) env('AI_BUST_TARGET_MM', 100),   // the longest side of a generated model when nobody says otherwise
    // photo size guess → volume: box volume × typical fill of a printed part (hollow-ish objects)
    'photo_fill_factor' => 0.35,
];
