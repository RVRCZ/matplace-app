<?php

// The page for the query "qr code keychain" (docs/AP.md §1). 'heading' = the page's H1, 'h1' = the heading of the content under the tool.
return [
    'title' => 'QR code keychain with your logo, 3D printed, free model',
    'heading' => 'Key ring with a logo and a QR code',
    'description' => 'Upload a logo and paste a link. The front carries the logo in raised colours, the back a smooth QR code a phone reads. We print it, or download it free.',
    'h1' => 'How the QR code key ring is made and how to keep the code readable',
    'intro' => [
        'The tool joins two things in one key ring: a logo, a picture or a name on the front, and a QR code with a web address or a short text on the back. The colours of the logo stand one above another, each 0.6 mm higher by default. The code is level with the surface instead, so the back is smooth. The key ring is 36 to 80 mm wide, 2.4 to 6 mm thick without the logo, and shaped as a tag or a rounded square with the eyelet at the top in the middle. The tool watches the size of the code: one module must be at least 0.9 mm, otherwise it says how much to shorten the link or widen the key ring. It also warns you when the colours of the code and the key ring are too close.',
        'An example from a control slice (26 December 2026, PLA): the key ring with our logo, 50 × 58 × 4.4 mm, has modules of 1.4 mm and four filaments, and prints in about 35 minutes including the changes. It prints with the code down and without supports. Two colours share a layer only in the first 0.6 mm, where the code lies; above it every layer has one colour, so the printer changes filament only a few times. It needs a printer that changes filament by itself. Our farm prints up to four colours in one piece, so the code may share a colour with the logo.',
    ],
    'steps' => [
        ['name' => 'Paste the link', 'text' => 'Choose whether the code opens a website or shows a text. A shorter address means larger modules and easier reading. Under the preview you see how large one module is.'],
        ['name' => 'Upload a logo or type a name', 'text' => 'A drawing with a few solid colours works best, as PNG, JPG, WebP or SVG. You can add a caption of up to 24 characters under the logo, or use only the caption without a picture.'],
        ['name' => 'Set the size and the colours', 'text' => 'Adjust the width, the thickness and the hole of the eyelet; a ring around it can take one of the colours of the logo. Tap a circle to change the colour of the key ring, the code or any colour of the logo, and use the arrows to change their order.'],
        ['name' => 'Check both sides and order', 'text' => 'The "Logo" and "QR code" buttons over the preview turn the key ring. Then go on to the price of the print, or download the model free.'],
    ],
    'faq' => [
        ['q' => 'Will a phone read the code on every key ring?', 'a' => 'It needs large enough modules and contrast. A dark code on a light ground is the safest; on a dark key ring the code gets a light area. Before a larger order have one piece printed and try the code on it.'],
        ['q' => 'Can the link be changed after printing?', 'a' => 'No, the code is part of the print. If the target may change, use an address on your own domain that you can redirect.'],
        ['q' => 'How long a link fits?', 'a' => 'That depends on the width of the key ring. When the link is too long for the chosen width, the tool says how many characters fit or how many millimetres of width are needed.'],
        ['q' => 'What do I need to print it at home?', 'a' => 'A printer that changes filament by itself (AMS, MMU, ACE) and as many spools as the key ring has colours. The project you download has the colours assigned already. The code lies in the first layer in two colours, so a manual change at one height is not enough.'],
        ['q' => 'What ring fits the eyelet?', 'a' => 'The default hole is 5 mm and fits a common key ring; you can set it from 3 to 8 mm. The metal ring is not part of the print.'],
    ],
    'examples' => [
        'A 50 mm key ring with the matplace logo: four filaments, the code in the dark green of the logo.',
        'A blue key ring with a paw and the name Rex, a web link on the back.',
        'A key ring with the name Jana and no picture, white letters on blue.',
    ],
];
