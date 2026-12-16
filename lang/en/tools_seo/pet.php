<?php

return [
    'title' => 'Dog or cat figurine from a photo: custom 3D print',
    'heading' => 'Dog or cat figurine from a photo',
    'description' => 'A 3D figurine of your dog or cat from a photo in minutes. Three styles, a base with the name, a check of thin legs. Printed by us, or a free download.',
    'h1' => 'A pet figurine from a photo',
    'intro' => [
        'The tool turns a photo of a dog, a cat or another animal into a 3D figurine to print. There are three styles: the realistic one keeps the proportions and the fur, the tabletop miniature has its legs, tail and ears thickened as if modelled in clay, the cartoon one has a big head and rounded shapes. The figurine always stands on a base, and the base can carry the name.',
        'With animals it is the thin legs and the tail that break off a print most often. So we measure the finished figurine and tell you how thick its thinnest place is. Under 2.5 mm we suggest another style or a bigger size. A figurine usually takes 1 to 3 minutes. You see the print price in the calculator before you order. You order the print from us, or download the model for your own printer for free. We delete the photo as soon as the figurine is made.',
    ],
    'steps' => [
        ['name' => 'Upload a photo of your pet', 'text' => 'One animal, the whole body with the legs and the tail, from the side or at an angle, a calm pose and a plain background. Photos of the other side and of the back are optional.'],
        ['name' => 'Pick a style', 'text' => 'Realistic, a tabletop miniature, or a cartoon. For the miniature you choose how much material to add.'],
        ['name' => 'Choose the size and the base', 'text' => 'The size goes from 30 to 250 mm. The base is oval, round, or a taller plinth with a name. The name is optional.'],
        ['name' => 'Make the figurine', 'text' => 'Tick the consent and press "Make the figurine". It takes 1 to 3 minutes; meanwhile you can leave and come back by the link in the address bar.'],
        ['name' => 'Check it and order the print', 'text' => 'Turn the figurine and see its thinnest place. The base and the name can be changed without a new generation. Then order the print, or download the model.'],
    ],
    'faq' => [
        ['q' => 'Which photo works best?', 'a' => 'The whole animal from the side or at a three-quarter angle, taken at its own height, calm, sitting or standing, in front of a plain background. There should be no person in the photo: a hand holding the animal would become part of the figurine. A leash and a collar do not matter.'],
        ['q' => 'How long does it take?', 'a' => 'Usually 1 to 3 minutes, a cartoon figurine about a minute longer. You can close the page and come back by the link that appears in the address bar once it has started.'],
        ['q' => 'What does it cost?', 'a' => \App\Domain\Farm\ProductPrice::enabled() ? 'You can create a figurine for free within the daily limit (:guest without an account, :account with one). Once your model is ready, the print price updates with size and quantity. Delivery is extra. The model is free to download.' : 'Making a figurine is free within the daily limit (:guest without an account, :account with one). You pay only for a print, which has a fixed price by size, the custom model included: :statue_tiers (per piece, without delivery). The model can be downloaded for free.'],
        ['q' => 'How big can the figurine be?', 'a' => 'From 30 to 250 mm in its longest dimension, base included. A smaller figurine has thinner legs and a thinner tail, so for small sizes we recommend the miniature or the cartoon style.'],
        ['q' => 'What if the legs or the tail are thin?', 'a' => 'The page shows how many millimetres the thinnest place has. Under 2.5 mm it breaks easily in print. The tabletop miniature, which thickens the legs, the tail and the ears, helps; so does the cartoon style or a bigger size.'],
        ['q' => 'What happens to my photo?', 'a' => 'The photo goes only to our supplier of model generation (Tripo) and we delete it as soon as the figurine is made. For a cartoon figurine we delete the redrawn picture too. Only those with the link see the figurine.'],
    ],
    'examples' => [],
];
