<?php

return [
    'title' => 'Custom trophy: a figure on a named base (3D print)',
    'description' => 'A trophy from a photo, a ready figure (ball, cup, bicycle, runner) or your own model, on a base with a name plate. Series with names; price at once.',
    'h1' => 'Custom trophy with a base and a name',
    'intro' => [
        'The tool puts a trophy together: the figure stands on a base with a name plate. The figure comes from a photo of a person or an animal, from our ready-made figures (ball, cup, star, medal, bicycle, runner) or from your own model. The faceted style is gold on a black base with a gold inscription.',
        \App\Domain\Farm\ProductPrice::enabled() ? 'For a set, put each name on a separate line. Add a dedication to the base and order the whole set together.' : 'Need more pieces? Write the names one under another, one line is one piece, a second line after a semicolon. The figure is made once, each name is only another base. One piece and every piece of a series has a fixed price by the height of its figure. When the figure is taller than the price list reaches, we send the price of the series individually within one working day.',
    ],
    'steps' => [
        ['name' => 'Pick the figure', 'text' => 'Upload a photo, choose a ready-made figure, or upload your own model.'],
        ['name' => 'Set the style and size', 'text' => 'Faceted or smooth style and the height of the figure from 80 to 200 mm.'],
        ['name' => 'Choose the base', 'text' => 'A plinth with a plate, round, square, hexagon or column, and its height.'],
        ['name' => 'Write the inscription', 'text' => 'The first and second line on the plate. The page shows at once whether the name fits.'],
        ['name' => 'Order', 'text' => 'The price is shown under the settings. A series with names is ordered and paid at once, with one delivery.'],
    ],
    'faq' => [
        ['q' => 'How much does a trophy cost?', 'a' => \App\Domain\Farm\ProductPrice::enabled() ? 'The price beside the model includes the base. For a set you will see the total and average per trophy. Delivery is extra.' : 'One piece and every piece of a series has a fixed price by the height of the figure: :trophy_tiers (per piece, without delivery).'],
        ['q' => 'How many pieces at once?', 'a' => 'At most 50 pieces with names in one series.'],
        ['q' => 'What colours does the trophy have?', 'a' => 'A gold figure, a black base and a gold inscription. The colours are set by themselves.'],
        ['q' => 'What if the name is long?', 'a' => 'The page marks it red at once and blocks the order until you shorten it.'],
        ['q' => 'Can I upload my own model?', 'a' => 'Yes, an STL, 3MF or OBJ file, for example from Printables.'],
    ],
    'examples' => [],
];
