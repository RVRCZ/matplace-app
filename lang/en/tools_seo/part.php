<?php

return [
    'title' => 'Spare part made to measure from a photo (3D print)',
    'description' => 'Upload a photo of a spare part and write what it is. AI designs a model with exact dimensions, you tune every dimension with a slider and order the part.',
    'h1' => 'Spare part made to measure from a photo or a description',
    'intro' => [
        'The tool designs a technical part: a gear, a bracket, a cap, a spacer or an adapter. A photo of the part, a photo of the place it belongs to, or a photo next to a ruler is enough, plus a sentence about what it is. The AI asks only for the two or three dimensions it cannot do without and fills in each one with an estimate from the photos. You just confirm it or type your own value.',
        'The result is a parametric model with exact dimensions. Every dimension has a slider and a number field, the part redraws itself after a change and you see an orientation price for printing at once. An estimate from a photo is only an estimate: measure the dimensions the fit depends on with calipers before you order. We delete the photos from the server after the design.',
    ],
    'steps' => [
        ['name' => 'Add photos and a sentence', 'text' => 'Upload up to three photos: the part itself, the place it belongs to, and the part next to a ruler. Each one is optional, one is enough. Write what it is and where it goes.'],
        ['name' => 'Confirm the dimensions', 'text' => 'We show two or three dimensions the part stands on, each with an estimate from the photos. Confirm them, or overwrite them with measured values.'],
        ['name' => 'Have the part designed', 'text' => 'Tap "Design the part". The design takes a moment, then the model opens in the preview.'],
        ['name' => 'Tune the dimensions and the colour', 'text' => 'Move a slider or type a number for each dimension. Pick a colour and, if you like, say in words what to change.'],
        ['name' => 'Go to printing', 'text' => 'The button takes you straight to the order, where you see the exact price before you pay anything.'],
    ],
    'faq' => [
        ['q' => 'What parts can the tool design?', 'a' => 'Simple technical parts you can describe with dimensions: gears, brackets, caps, lids, spacers, adapters and the like. When the whole thing is too big, it designs a printable part of it, such as a handle or a boot.'],
        ['q' => 'What can it not do?', 'a' => 'It will not design a part from a drawing with tolerances, a thread to a standard or a part that has to carry a heavy load. A plastic gear in a drill gearbox will not last long, and the tool says so with the design.'],
        ['q' => 'Will the part fit exactly?', 'a' => 'Nobody can promise that. Dimensions from a photo are an estimate that can be a few percent off. Measure the ones the fit depends on with calipers before you order, and overwrite them in the panel.'],
        ['q' => 'How much does printing the part cost?', 'a' => 'Under the preview you see a price range from the volume of the part, the material and the number of pieces. The next page shows the exact price before you pay anything. The design is free, the number of free designs is limited.'],
        ['q' => 'What if the part cannot be designed?', 'a' => 'The page says so at once. You can upload your own model, or leave an e-mail and we write to you when it works. You pay nothing for that.'],
        ['q' => 'What happens to my photos?', 'a' => 'We use them only to design the part. The copy the design works with is deleted after the design; another copy for changes in words is kept for 30 days at most.'],
    ],
    'examples' => [],
];
