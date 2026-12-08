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
    // The pet figurine together with its owner (15 Nov 2026): hidden until it is tuned (Roman, 29 Nov 2026). Off, the choice
    // stays in the page but is not shown, so the animal goes alone; a figurine made with its owner still opens as it was.
    'pet_owner' => (bool) env('FEATURE_PET_OWNER', false),

    // "Why are you leaving?": the question shown once to a visitor about to leave a tool's page or an unpaid order
    // (resources/views/partials/exit_survey.blade.php, Roman 29 Nov 2026). Off = the window is not on the pages.
    'exit_survey' => (bool) env('FEATURE_EXIT_SURVEY', true),
    // "Proč zatím neobjednáváte?" (Roman, 8 Dec 2026): a small bar under the price of an unpaid order, 25 s after the price is shown, one tap,
    // once per order (resources/views/partials/order_question.blade.php, resources/js/calc/order_question.ts). It replaces the window
    // above on the order page and has its own switch: exit_survey stays off on prod (13 shown, 0 answers), this one is on by default.
    'order_question' => (bool) env('FEATURE_ORDER_QUESTION', true),
];
