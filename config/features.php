<?php

/*
 * Switches for whole parts of the product. Off = routes, buttons and prices of that part are hidden; the code and the
 * data stay, so it can come back without a rewrite.
 */
return [
    // Marketplace: price profiles and printers' price lists in the calculator, "make it for me" inquiries, quotes,
    // public printer pages, the printer role. Phase 1 of the public print farm runs without it: the calculator
    // shows the slicer's facts (size, time, material) and the only price is the farm's.
    'marketplace' => (bool) env('FEATURE_MARKETPLACE', false),

    // "Why are you leaving?": the question shown once to a visitor about to leave a tool's page or an unpaid order
    // (resources/views/partials/exit_survey.blade.php, Roman 29 Nov 2026). Off = the window is not on the pages.
    'exit_survey' => (bool) env('FEATURE_EXIT_SURVEY', true),
];
