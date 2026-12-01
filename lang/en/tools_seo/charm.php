<?php

// The page for the query "custom charm 3d print" (docs/AP.md §12). 'heading' = the page H1, 'h1' = the heading of the content under the tool.
return [
    'title' => 'Keychain from a picture or a name, 3D printed, free STL',
    'heading' => 'Keychain and charm from your own picture or name, 3D printed: for keys, bags and backpacks',
    'description' => 'A picture, logo or name becomes a keychain in filament colours with the eyelet on top. Add text on the back too. Printed by us, or a free STL.',
    'h1' => 'How the keychain is made, where the eyelet goes and what it costs',
    'intro' => [
        'The tool turns a picture or a name into a keychain, a charm for a bag, a backpack, a zip pull or a gift tag. The page opens with a picture: the keychain follows its outline. Switch to "With a name" and you get a plate with a name; a text, a logo or a relief from a photo goes on the back (with a picture or a name, only there). Upload a PNG, JPG, WebP or SVG, pick a motif from the library, or type a name in one of thirty typefaces; loose pieces of a typeface are tied with a bridge so that the charm holds together. The background disappears by itself and the picture is reduced to 1 to 8 colours of filaments we have in stock on the farm. The charm follows the outline of the picture, or is a circle or a rectangle, 20 to 120 mm wide and 2 to 6 mm thick, with a frame of up to 3 mm round the picture. The eyelet starts on top above the centre of mass so that the keychain hangs straight; a slider or dragging in the preview moves it anywhere along the outline, with a hole of 2 to 6 mm and a wall of 1.5 to 3 mm. The key ring is not part of the print. The colours lie one on another, each 0.6 mm higher unless you change it.',
        'An example from the production calculator (28 October 2026, PLA): the happy ghost from the library, 45 mm wide and 3 mm thick, weighs 3 g and prints in 7 minutes (calculation /c/mca5ddgfzctt); the name Ela in a script, 60 mm wide, weighs 3.7 g and prints in 12 minutes (calculation /c/gmfsgcpwmjl8). Several pieces of the same design go in as the quantity and the price per piece falls; charms with different names are different designs. Our farm prints up to four colours in one print, the base and three more; you confirm the spool of each colour when ordering. The STL, a ZIP with one STL per colour and the slicer project download free, without registration.',
    ],
    'steps' => [
        ['name' => 'Upload a picture or type a name', 'text' => 'Upload a picture, pick one from the library, or reuse one you uploaded earlier. Instead of a picture you can type a name or a short text on one or two lines.'],
        ['name' => 'Tune the outline and colours', 'text' => 'A slider from 0 to 100 sets how much of the background goes; edges can be smoothed by up to 1 mm. Choose the number of colours, give each a filament in the colour window and, if you like, join two colours into one.'],
        ['name' => 'Set the size and the eyelet', 'text' => 'Enter the width, the thickness and a frame of up to 3 mm round the picture, with a bevelled edge if you want one. The eyelet is on top so that the keychain hangs straight; grab it in the preview and drag it to the point it should hang from, or put it back with the "On top" button.'],
        ['name' => 'Order the print or download', 'text' => 'Next to the preview you see the size; the calculation after "Continue" shows the exact price and print time. You can also download the model as an STL, a ZIP with one STL per colour or a slicer project, free and without registration.'],
    ],
    'faq' => [
        ['q' => 'Can I use just a name instead of a picture?', 'a' => 'Yes. Type one or two lines and pick one of thirty typefaces, from bold sans serifs to handwriting. The tool ties loose pieces together with a small bridge so that the charm holds together, and tells you so.'],
        ['q' => 'Where can the eyelet go, and what goes through it?', 'a' => 'By default on top above the centre of mass, so that the keychain hangs straight. You move it anywhere on the outline: by a slider, or by dragging it in the 3D preview. The hole is 2 to 6 mm, 3 mm by default, and the ring wall 1.5 to 3 mm. A common key ring and a backpack carabiner pass through a 3 mm hole; neither is part of the print.'],
        ['q' => 'How big a hole does a key ring need?', 'a' => 'For an ordinary ring of 25 to 30 mm a 4 to 5 mm hole is enough; for a carabiner or a thicker ring enlarge it up to 6 mm. The ring is not part of the print.'],
        ['q' => 'Can I add a text or a phone number on the back?', 'a' => 'Yes. In the step "Decoration" you add a text, a logo or a relief from a photo. The front belongs to the picture or the name, so with them decorations go on the back; on a plate with neither, on the front too.'],
        ['q' => 'How are the colours printed?', 'a' => 'The colours lie one on another, each 0.4 to 1.2 mm higher. Every layer is therefore a single filament, which you swap at the right height; the project for OrcaSlicer, Bambu Studio and PrusaSlicer contains the swaps. Colours flush with the surface and a rim in its own colour need a printer that changes filament by itself (AMS, MMU, ACE).'],
        ['q' => 'What is the charm printed from, and does it last on keys?', 'a' => 'We recommend PLA; it prints flat, face up and without supports. A thickness of 3 mm and a 2 mm eyelet wall take keys in a pocket, and the tool warns about thin motifs under 0.8 mm. For a charm that will get warm, for example in a car in the sun, PETG is the better choice.'],
    ],
    'examples' => [
        'Happy ghost 45 mm wide, white with dark eyes and pink cheeks: 3 g, 7 minutes.',
        'Smiling yellow star 50 mm wide, the eyelet on a point.',
        'A keychain with the name Ela in handwritten letters on a plate, 60 mm wide, the eyelet on top.',
    ],
];
