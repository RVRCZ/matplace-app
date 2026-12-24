<?php

/*
 * Public print farm ("Rent a printer"). These are the DEFAULTS: every value under `settings` can be changed in
 * /admin/farm/settings (stored in farm_settings) without a deploy. Printers, materials, colours and slots are rows
 * in the database (seeded by FarmSeeder), never code.
 */
return [
    'enabled' => (bool) env('FARM_ENABLED', true),

    'ffmpeg' => env('FFMPEG_BIN', 'ffmpeg'),   // time-lapse of finished prints; missing = no video, frames stay

    // private disk for print files, G-code and camera snapshots (config/filesystems.php)
    'disk' => 'farm',

    // the print files of a closed order (G-code, prepared STL, frames) stay this many days after its last change of
    // state, then matplace:prune takes them (docs/AL.md §16). Under 7 the weekly video loses the week's first prints.
    'files_retention_days' => 7,

    // No order is sliced before its customer asks for the price: every new order waits for the choices (colour, kind,
    // quality, strength, copies, size) and its page has one button, "Spočítat cenu" (docs/AN.md §26). Off = a small model
    // is sliced the moment its order is made, as it was until 14 Nov 2026; a big model waits either way (below).
    'slice_on_demand' => (bool) env('FARM_SLICE_ON_DEMAND', true),

    // The price is known at once and binding, before any slice (docs/AN.md §27, Roman 1 Dec 2026): the waiting order's
    // page prices the choices from an estimate (App\Domain\Farm\PreSliceQuote), the customer pays from there, the slice
    // runs after the payment and the print starts by itself. Only with `slice_on_demand` on; off = the button
    // "Spočítat cenu" and payment after the slice, as before.
    'quote_before_slice' => (bool) env('FARM_QUOTE_BEFORE_SLICE', true),
    'product_pricing' => (bool) env('FARM_PRODUCT_PRICING', true),

    'quote' => [
        // print minutes of one piece without a slice, fitted on 317 production orders (1 Dec 2026):
        // exp(intercept + grams·ln g + height·ln h + area·ln a + supports·s + family + quality); g = estimated grams of
        // one piece, h = height as printed in mm, a = surface of one piece in cm², s = 0…1 supports
        'minutes' => [
            'intercept' => 0.50, 'grams' => 0.48, 'height' => 0.15, 'area' => 0.28, 'supports' => 0.27,
            // by the prefix of FarmPrinter::key; any other machine 0
            'family' => ['kobra-x' => 0.09, 'core-one' => 0.16, 'kobra-3-max' => -0.10],
            'quality' => ['fine' => 0.54, 'standard' => 0.12, 'draft' => 0.0],
        ],
        // supports left to the slicer (auto): s ramps with the overhanging share of the surface (ShapeRange's edges);
        // a model whose share nobody measured counts half
        'overhang_share' => [0.05, 0.3],
        'supports_unknown' => 0.5,
        // a map of a place from measurements (/tools/map, docs/W.md section 12): a flat plate with hundreds of small walls and
        // a large top surface prints longer than the formula fitted on figures says. A control slice of Útušice 180 mm took
        // 7 h 44 min against 4 h 33 min – 5 h 21 min estimated (31–41 % low): the minutes of such a map are multiplied by this
        'map_minutes_factor' => (float) env('FARM_QUOTE_MAP_MINUTES', 1.5),
        // … which was still 14 to 41 % low on real slices (docs/W.md section 13). A map that carries the length of its outlines
        // (notes.print.wall_m, counted by the builder) is timed by PreSliceQuote::mapMinutes instead:
        //   minutes = (per_gram · grams + per_wall_m · wall_m) · family · quality · margin
        // fitted on 18 slices of 11 places and two tiles of a village (180 and 250 mm plates, Orca, the repository's profiles, infill 10 %, no supports):
        // −7 … +7 % before the margin, −5 … +9 % with it. `family`: the same map on the Kobra 3 Max profile takes 3 % longer than on the S1 (the
        // figures' formula says 10 % shorter: wrong for maps), on the Kobra X 13 % longer (two slices); the Core One could not
        // be sliced here, its number is the figures' one. `quality`: the figures' ratios. `per_plate_mm`: for a map without
        // wall_m, added to map_minutes_factor for every millimetre of plate over 100.
        'map' => [
            'per_gram' => 1.23, 'per_wall_m' => 1.22,
            'margin' => (float) env('FARM_QUOTE_MAP_MARGIN', 1.02),
            'family' => ['kobra-3-max' => 1.03, 'kobra-x' => 1.13, 'core-one' => 1.17],
            'quality' => ['fine' => 1.52, 'standard' => 1.0, 'draft' => 0.89],
            'per_plate_mm' => 0.004,
            // a map in its colours on the tool changer (MapColours, docs/W.md section 20): every colour change of a layer (the
            // painted file's count, PaintedColors::changes) adds this many minutes; measured with Orca 2.5 and the INDX profiles
            // on two maps of 1 and 1.5 km (400 and 419 min in colours against 277 in one colour, 381 and 469 changes): 0.26–0.30
            'tool_change_min' => (float) env('FARM_QUOTE_MAP_TOOL_CHANGE_MIN', 0.32),
            // … and this many grams (the INDX wipes the nozzle, it purges almost nothing: the colour slices weighed what the one-colour one did)
            'tool_change_g' => (float) env('FARM_QUOTE_MAP_TOOL_CHANGE_G', 0.0),
        ],
        // a model nobody could print on one plate is not priced before the slice (PreSliceQuote::printable): longest side in
        // mm and volume in cm³ as it prints; over either the order waits for the slice as before the quote. Order 599
        // (1 Dec 2026): a life-size statue cut into 42 pieces in one file, a mesh of 199 shells, 185 m³ by the volume, 38 tons
        'max_mm' => 600,
        'max_cm3' => 20000,
        // the slice after the payment costs more than promised by over this share AND over this many crowns: the paid
        // order waits for the operator (approve or cancel) instead of going to the queue
        'hold_percent' => (float) env('FARM_QUOTE_HOLD_PERCENT', 30),
        'hold_czk' => (float) env('FARM_QUOTE_HOLD_CZK', 50),
    ],

    // The colour an order of a figure made from a photo (bust, figure, pet) opens with: the loaded spool whose name holds
    // `name` (accents and case do not matter), else the loaded one nearest to `hex`. Roman, 15 Nov 2026: Marrakech bronze.
    // Supports of a figure made from a photo (bust, figure, pet): overhangs flatter than this are propped. The farm's own
    // angle (support_threshold_angle, 25) left a dog's belly with too little under it (F26-000171); 40 was measured
    // (+6.6 g, +36 min on a test dog), Roman chose 32 on 16 Nov 2026.
    'support_threshold_angle_figure' => (int) env('FARM_SUPPORT_ANGLE_FIGURE', 32),
    // a figure on its own base (a trophy, a bust, a pet) is sliced with an Orca support blocker over its base (docs/AX.md §24): no supports
    // on the base's walls, under its letters or rising from the bed beside it; false = as before
    'support_blocker' => (bool) env('FARM_SUPPORT_BLOCKER', true),
    // how far the blocker reaches beyond the base (mm of the model): its walls and cap stay free, the figure's trees go to the bed beside
    // it where they can and stand on its top only where they cannot ("combined supports", docs/AX.md §25)
    'support_blocker_margin_mm' => (float) env('FARM_SUPPORT_BLOCKER_MARGIN', 3.0),
    // The supports of a print with silk in it let go before the model does (F26-000250, docs/AL.md §10.14): the model lies at least
    // this far above them (mm for a 0.4 nozzle, in whole layers: 0.24 at 0.12 mm, 0.2 at 0.2 mm), on this many top interface layers
    'silk_support_gap_mm' => (float) env('FARM_SILK_SUPPORT_GAP', 0.2),
    'silk_support_interface_layers' => (int) env('FARM_SILK_SUPPORT_INTERFACE', 1),
    // A figure on its own base (trophy, bust, pet; F26-000251, docs/AL.md §10.15): this many walls (0 = the profile's own), so a thin ankle
    // prints solid; its trees stand off the base's top by the gap above, on a first interface layer of lines this far apart (mm)
    'figure_wall_loops' => (int) env('FARM_FIGURE_WALLS', 4),
    // … and every cross-section of it smaller than this (mm²) prints solid (Orca minimum_sparse_infill_area; 0 = the profile's 15)
    'figure_solid_area_mm2' => (float) env('FARM_FIGURE_SOLID_AREA', 100),
    'figure_support_bottom_spacing' => (float) env('FARM_FIGURE_SUPPORT_BOTTOM_SPACING', 1.0),
    // … and its trees let go of the figure itself (F26-000280, 20 Dec 2026: a horse's legs of 2–4 mm snapped with the supports): the
    // model lies whole layers of at least this many mm above them, and they keep this far from its sides (mm; 0 = the key is left alone).
    // Measured on that horse (slice only): 16.4 → 15.3 g of supports, contact under the legs −16 %, beside them −24 %, −2 min
    'figure_support_gap_mm' => (float) env('FARM_FIGURE_SUPPORT_GAP', 0.24),
    'figure_support_xy_mm' => (float) env('FARM_FIGURE_SUPPORT_XY', 0.8),
    // … and a figure made from a photo is offered and ordered only in sizes where its thinnest carrying place (a leg under the body, a
    // neck under the head; engines/python/thin_tool.py) is at least this thick, mm (0 = no size is held back). That horse: 1.9 mm at
    // 100 mm, so from 215 mm; a sitting dog 5.6 mm: no limit; two standing dogs 3.6 mm: from 115 mm
    'figure_min_section_mm' => (float) env('FARM_FIGURE_MIN_SECTION', 4.0),
    'figure_min_section_timeout' => (int) env('FARM_FIGURE_MIN_SECTION_TIMEOUT', 60),
    // A customer's own file (a CAD part, a figure from an AI chat) is measured the same way after it is ready, on the queue, so the
    // price never waits for it (MeasureCarry). Nothing is held back: the check at the order only advises when the thinnest carrying
    // place is under this, mm (0 = not measured). 14 uploads of Nov–Dec 2026: parts, logos and reliefs 4–41 mm, one figure 1.4 mm.
    'upload_carry_advice_mm' => (float) env('FARM_UPLOAD_CARRY_ADVICE', 2.5),

    // The outer wall of a figure made from a photo, mm/s (0 = the profile's own). Measured on the test dog, Kobra X,
    // 0.2 mm: 200 and 80 → 238 min, 60 → 243, 45 → 250, 35 → 261.
    'figure_outer_wall_speed' => (int) env('FARM_FIGURE_OUTER_WALL', 45),

    // Where an order's wall loops start and end (docs/V.md §7, Roman 5 Dec 2026): the seam goes into a sharp corner, or to the
    // back of a model whose front we know, and on round shapes it is spread out by the scarf joint that was tested on the farm.
    // `scarf`: TestPrintService::SCARF for every farm order (conditional: a loop with a sharp corner keeps its seam there);
    // `back_for_tools`: seam_position back for models of our own tools, when their back still faces the rear of the plate.
    'seam' => [
        'scarf' => (bool) env('FARM_SEAM_SCARF', true),
        'back_for_tools' => (bool) env('FARM_SEAM_BACK_FOR_TOOLS', true),
    ],

    'figure_color' => ['name' => env('FARM_FIGURE_COLOR', 'marrakes'), 'hex' => '#a9713f'],

    // A big model's order is not sliced before the customer has chosen the settings and confirmed the colour
    // (docs/AL.md §11). What is big is decided with the first page in one place (App\Domain\Calculation\BigModel:
    // engines.mesh.decimate_above triangles, engines.mesh.big_slice_s). The page says how long the slice will take: the
    // calculation's slice with a margin, or `seconds_per_million` triangles, never under `min_seconds`.
    'big_model' => [
        'seconds_per_million' => (int) env('FARM_BIG_MODEL_S_PER_M', 150),
        'min_seconds' => (int) env('FARM_BIG_MODEL_MIN_S', 120),
        // a copy beyond the first adds this share of one piece's slice when the copies print as instances of one object
        // (App\Domain\Farm\BigModel::copiesFactor, docs/AL.md §11.10; measured 0.37–0.45 on the tree of 8 Nov 2026)
        'instance_share' => (float) env('FARM_BIG_MODEL_INSTANCE_SHARE', 0.4),
        // an order of a big model nobody asked the exact price for is cancelled after this many days (matplace:prune)
        'waiting_days' => (int) env('FARM_BIG_MODEL_WAITING_DAYS', 7),
    ],

    // an order without an account (docs/AO.md): how many a guest makes from one address in an hour (the daily limit of
    // `daily_slices_per_user` counts the guest's session too), and after how many unpaid days matplace:prune cancels it
    'guest' => [
        'orders_per_hour_ip' => (int) env('FARM_GUEST_ORDERS_PER_HOUR_IP', 10),
        'unpaid_days' => (int) env('FARM_GUEST_UNPAID_DAYS', 7),
    ],

    // Orca props every face flatter than this many degrees from the horizontal, so a higher number means more supports
    // (docs/AL.md §17): above the slicer profile, below a printer's overrides; a test print may only lower it (TuningAdvisor)
    'support_threshold_angle' => (int) env('FARM_SUPPORT_THRESHOLD_ANGLE', 25),

    // Several copies of a piece print as instances of one object in a 3MF project (PrepareFarmOrder::instanceProject,
    // docs/AL.md §11.10). The project holds the piece's mesh as XML: a piece of more triangles than this (one that could not
    // be thinned under decimate_above) is glued into one mesh as before instead
    'copies' => [
        'instances_max_triangles' => (int) env('FARM_INSTANCES_MAX_TRIANGLES', 1500000),
    ],

    // extra slicer profiles uploaded for new printers/materials; looked up before engines/orca/profiles
    'profiles_dir' => storage_path('app/farm/profiles'),

    // One print takes as many colours as the machine that prints it has spool positions (App\Domain\Farm\ColorLimit,
    // docs/AL.md §19: the Kobra X 3 on the rack + 4 in the ACE = 7, a Kobra S1 4, a Core One with the INDX 8); this is
    // the safety ceiling no machine's count may pass, whatever its slots table says.
    'max_colors_ceiling' => (int) env('FARM_MAX_COLORS_CEILING', 16),

    // A machine whose changer (ACE) was taken off prints from the spool fed straight into its head (docs/AL.md §24):
    // its G-code copy selects no spool position, like a one-filament file the slicer writes for a printer with a single
    // spool. Not verified on a real Kobra S1 without an ACE; should its firmware refuse a file without a tool line,
    // true brings back the `M104/M109` + `T0` lines every other machine gets.
    'direct_spool_tool_line' => (bool) env('FARM_DIRECT_SPOOL_TOOL_LINE', false),

    // The giant statue (/tools/giant, docs/AW.md): a figure up to 3 m cut into numbered pieces, each printed on a farm machine.
    // The measures the page and the order read; the two the admin changes live in `settings` (giant_bed, giant_deposit_from).
    'giant' => [
        'min_height_cm' => 50,
        'max_height_cm' => 300,
        'default_height_cm' => 180,    // "like a person"
        'max_parts' => 99,             // above it the cut is refused (the part files are named piece_1 … piece_99)
        'box_kg' => 10,                // one shipping box takes this much of the parts
        'box_price_czk' => 60,         // a box's price without VAT, in the order's fixed fee
        'parcel_max_kg' => 15,         // up to this the parts go as a parcel, above it a pallet or pick-up
        'deposit_from_czk' => 15000,   // the default of the setting giant_deposit_from
        'deposit_share' => 0.6,        // the deposit's share of the price (Roman, 1 Dec 2026)
        'fill_factor' => 1.0,          // grams of a part = its volume × density × this (the slicer's walls and infill, tuned on real prints)
        'g_per_hour' => 40,            // the throughput floor of a part: minutes >= grams / this × 60. A PLACEHOLDER until the first real statue print measures it
        'days_machines' => 10,         // a CEILING of the machines the days are spread over (the real number is counted from the farm, docs/AW.md)
        'max_printers' => 0,           // read by the farm side: 0 = every machine may take a piece
        'cuts_guest' => 5,             // cuts of the statue a visitor may start in a day (the first model starts one, every move of the slider another): a guest, an account
        'cuts_user' => 15,
    ],

    'settings' => [
        // ── upload and abuse limits ──────────────────────────────────────────
        'max_upload_mb' => (int) env('FARM_MAX_UPLOAD_MB', 120),
        'daily_slices_per_user' => (int) env('FARM_DAILY_SLICES', 20),
        'min_model_mm' => 5.0,              // largest side below this = "extremely small part"
        'bed_margin_mm' => 2.0,             // kept free on each side of the plate
        'giant_bed' => '',                  // the machine a giant statue is cut for (its key); empty = the farm's largest bed
        'giant_deposit_from' => 15000,      // a giant statue dearer than this (CZK) is paid 60 % in advance; 0 = never
        // a giant statue whose whole calculated price (CZK) is above this is never priced on the page: the visitor sends an inquiry, the
        // farm sends an offer by e-mail, 60 % in advance, the rest before shipping or at pickup (Roman, 5 Dec 2026); 0 = every statue is ordered straight
        'giant_inquiry_from' => 3000,
        // the salespeople's price list of municipality models (App\Domain\Sales\SalesPrices, docs/W.md section 17), edited at
        // /admin/sales/prices. PLACEHOLDER numbers nobody has decided yet: `confirmed` stays false until the admin saves the list
        // with "the prices are confirmed", and no offer can be sent before that. Amounts in CZK without VAT.
        'sales_prices' => [
            // a tile (one printed plate) by the plate's side in mm
            'tile' => ['180' => 2900, '250' => 4900, '350' => 7900],
            // [from this many tiles, percent off the tiles]
            'discounts' => [[4, 5], [9, 10], [16, 15]],
            // optional surcharges per offer: a frame round the model, a label with the municipality's name
            'frame' => 1200,
            'label' => 600,
            'vat_percent' => 21,
            'valid_days' => 30,
            'delivery' => 'do 4 týdnů od objednávky',
            'vat_note' => 'Ceny jsou uvedeny bez DPH, DPH 21 % se připočítává. Platba na fakturu.',
            'confirmed' => false,
        ],

        // ── customer presets: quality = process profile key + layer, strength = infill ──
        'qualities' => [
            'draft' => ['layer_mm' => 0.28],
            'standard' => ['layer_mm' => 0.20],
            'fine' => ['layer_mm' => 0.12],
        ],
        'strengths' => [
            'low' => ['infill' => 10],
            'standard' => ['infill' => 15],
            'high' => ['infill' => 30],
        ],

        // ── price = h × time_factor × hourly + g × weight_factor × per_gram + fixed (+ VAT) ──
        'currency' => 'CZK',
        'hourly_rate' => 35.0,              // per printing hour, without VAT
        'fixed_fee' => 30.0,                // per order, without VAT
        'min_price' => 99.0,                // per order, without VAT
        'vat_percent' => 21.0,              // 0 = not a VAT payer
        'rounding' => 10.0,                 // final price rounded up to a multiple of this (0 = no rounding); 10 = like the calculator
        // statues made from a photo (bust, whole figure, pet) cost a fixed price by size instead of the computed one (StatuePrice):
        // pairs [up to mm of the largest dimension, CZK with VAT per piece]; above the last tier the computed price applies but
        // never under the last tier's price; [] = off. Decided 29 Nov 2026 (the computed price was around 200 Kč); the sizes moved up
        // on 8 Dec 2026 to the Czech competitors' (10 cm 490 Kč, 20 cm 990 Kč, Roman). THE ADMIN'S STORED VALUE WINS over this default
        // (farm_settings, /admin/farm/settings "Pevné ceny sošek z fotky"): a farm that ever saved its settings keeps its own list.
        'statue_prices' => [[100, 490], [150, 690], [200, 990], [250, 1490]],
        // key rings / charms from a picture (/tools/charm): price bands by the longest side, the same pairs as above (CharmPrice).
        // Ships EMPTY on purpose: with no band the page shows no price and the order is priced by the computed price, as before.
        // A band price is charged as set (the page shows it); a piece over the last band keeps the computed price.
        'charm_prices' => [],
        // a series of trophies (2+ pieces, /tools/trophy, docs/AX.md §19): the price of ONE piece by the height of its figure, the same pairs
        // [up to mm, CZK with VAT per piece] (TrophySeriesPrice); the series costs pieces × the band. A figure taller than the last band, or
        // [] = no price: the series goes to an inquiry. Placeholders of 6 Dec 2026, the owner sets them in the farm's settings.
        // Since 8 Dec 2026 ONE trophy costs its band too (StatuePrice::forOrder), not the statue price of its size.
        'trophy_series_prices' => [[80, 250], [120, 350], [160, 490], [210, 690]],
        // what the order page offers: packeta_point | packeta_home | pickup (in person, free). The farm has no place
        // to hand prints over yet, so pickup is off; the admin ticks it in the farm's settings once there is one.
        // The parcel prices are the table `shipping` below.
        // `letter` (an ordinary letter within Czechia, Shipping::LETTER) is added here by the admin
        'delivery_modes' => ['packeta_point', 'packeta_home'],
        // the letter: its price with VAT, and what still fits one (Shipping::letterFits). max_g is the letter with the envelope
        // (the post takes 50 g, the reserve is for the estimate); the sides are the inside of a padded C5 envelope
        'letter' => ['CZK' => 39, 'EUR' => 1.60, 'max_g' => 40, 'packaging_g' => 15, 'thickness_mm' => 15, 'mid_mm' => 150, 'long_mm' => 215, 'max_copies' => 3],
        // the sender on the letter's label, where an undelivered letter comes back (config/seo.php has the same seat)
        'letter_return' => 'matplace s.r.o., Rybná 716/24, 110 00 Praha 1',

        // ── credit (accounts in crowns; accounts in euros use `topup_eur` below) ──
        'topup_amounts' => [200, 500, 1000],
        'topup_min' => 100,
        'topup_max' => 20000,
        'generation_price' => 15.0,         // with VAT; a generation beyond the free daily quota, paid from credit (0 = quota is hard)

        // ── operation ────────────────────────────────────────────────────────
        'require_approval' => false,        // true = every paid order waits for an admin before it may print
        // a print the printer itself failed before it laid anything down (under 1 %) goes back to the queue once on its own;
        // off (the default) = every print that ends unfinished waits for the operator's word (docs/AL.md §25). A print
        // stopped by a person (on the printer's screen, cancelled from the admin) never prints again by itself.
        'auto_reprint_start' => false,
        'changeover_minutes' => 10,         // plate swap between two jobs, used for the queue estimate
        'offline_after_seconds' => 120,     // no heartbeat for this long = printer offline
        'snapshot_keep' => 1,               // snapshots kept per order (the last one is what people see)
        'terms_version' => '2026-10',
        'admin_email' => env('FARM_ADMIN_EMAIL', env('MAIL_FROM_ADDRESS')),
        // the owner's own address for the watch (docs/AU.md): a person wrote to info@, the server has a problem. Kept apart
        // from admin_email on purpose – that one is the shared box the farm's own notifications flood (Roman, 26 Nov 2026)
        'alert_email' => env('FARM_ALERT_EMAIL', ''),
        // ── what the operator is mailed about (OrderFlow::alertAdmin; one mail per event; Roman, 18 Oct 2026) ──
        'notify_paid' => true,              // a customer paid: who, what, which spool, where it prints and when
        'notify_printing' => true,          // an agent's printer began the first plate
        'notify_done' => true,              // the last plate came off, with the camera's last picture
        'notify_problem' => true,           // print failed, cancelled by the customer, start failed, printer offline, error pending, currency
        'notify_paused' => true,            // the printer paused a print by itself (with its reason, when it gave one); once per pause
        'notify_inquiry' => true,           // somebody left an e-mail on the home page's router: a person has to answer (docs/AN.md §22)
        // ── partner programme and discount codes (docs/AT.md): both OFF until the owner switches them on ──
        'affiliate_enabled' => false,       // the /r/CODE link, partner registration and pages, commissions
        'promo_codes_enabled' => false,     // the "Slevový kód" field on the order page and every discount
        'affiliate_percent' => 10,          // commission of a new partner, % of the order net of VAT (Roman, 17 Nov 2026)
        'affiliate_cookie_days' => 30,      // how long a click is remembered (Roman, 17 Nov 2026)
        'affiliate_payout_min_czk' => 100,  // commissions are paid out monthly once a partner's payable sum reaches this (Roman, 17 Nov 2026); smaller sums are carried over
        'affiliate_payout_day' => 1,        // the day of the month the payout is made (1-28)
        'affiliate_terms_version' => '2026-11-b',
        'notify_partner' => true,           // a new partner registered themselves: the operator is mailed
        // the e-shop's product photo of a filament shows to customers too (Roman 9 Nov 2026); off = admin only, as before
        'eshop_photos_public' => true,
        'video_prices' => false,            // price belongs in the description and the price series, not in a print Short (Roman, 9 Nov 2026)
        'shorts_publish_hour' => '18:00',   // one print Short a day, Europe/Prague (FarmVideos::nextSlot)
        // ── the home page's router (TODO #78, docs/AN.md §22; Roman's numbers, changed at /admin/farm/settings) ──
        'christmas_deadline' => '2026-12-15',   // the last day an order still arrives before Christmas (YYYY-MM-DD); empty = the page says nothing about Christmas
        'intake_reply_hours' => 24,             // within how many hours a person answers a request the router could not decide
        // Maty (docs/AN.md §30): what her talks, second looks at photos and digests may cost a day, in USD; above it only her fixed
        // texts and "leave a question" are left until midnight (changed at /admin/farm/maty)
        'maty_daily_usd' => 5.0,

        // ── product switches (the admin's value wins over .env; see App\Providers\AppServiceProvider) ──
        'marketplace' => (bool) env('FEATURE_MARKETPLACE', false),   // printers' marketplace: price lists, inquiries, quotes
        'farm_open' => true,                                          // false: the farm takes no new orders (running ones finish)
        'farm_public' => false,                                       // false: only admins see "rent a printer" (the farm is still being tried out)
        // the state of the whole service (App\Domain\Farm\FarmState, docs/AL.md §23): closed = farm_open off; paused is kept here
        'farm_state' => null,                                         // open | paused | closed; null = never saved (open or closed by farm_open)
        'farm_pause_until' => '',                                     // paused: the day printing starts again at the earliest (YYYY-MM-DD); empty = no date is named
        'farm_pause_note' => ['cs' => '', 'en' => '', 'es' => ''],    // paused: a short note for customers, per language (empty = the standard sentence alone)
    ],

    // Prices are defined in CZK. Accounts outside Czechia pay and are paid in EUR at this fixed rate (CZK per 1 EUR);
    // an amount in euros is rounded up to 0.10 € (App\Support\Money).
    'eur_rate' => (float) env('FARM_EUR_RATE', 25),

    // top-up of an account kept in euros
    'topup_eur' => ['amounts' => [10, 20, 50], 'min' => 5, 'max' => 800],

    /*
     * Parcels (Packeta). Data, not logic: change the numbers here, nothing else has to be touched.
     *
     * Prices are with VAT, per zone and kind (point = pickup point or box, home = to the address), in both
     * currencies: an account in crowns pays the CZK column wherever the parcel goes, an account in euros the EUR one.
     * They come from Packeta's client price list for Matoli s.r.o. valid from 30. 9. 2026 (cost of a parcel up to
     * 1 kg sent from Czechia incl. fuel, toll and the out-of-depot fee, plus a small reserve).
     * null = this kind is not offered in the zone; `only` narrows one country inside its zone.
     */
    'shipping' => [
        'zones' => [
            'CZ' => ['countries' => ['CZ'], 'point' => ['CZK' => 99, 'EUR' => 4.00], 'home' => ['CZK' => 149, 'EUR' => 6.00]],
            'SK' => ['countries' => ['SK'], 'point' => ['CZK' => 149, 'EUR' => 5.90], 'home' => ['CZK' => 175, 'EUR' => 6.90]],
            'EU1' => ['countries' => ['PL', 'HU', 'RO', 'SI', 'HR', 'BG', 'GR', 'LT'], 'point' => ['CZK' => 199, 'EUR' => 7.90], 'home' => ['CZK' => 225, 'EUR' => 8.90]],
            'EU2' => ['countries' => ['DE', 'AT', 'ES', 'PT', 'FR', 'IT', 'LV'], 'point' => ['CZK' => 249, 'EUR' => 9.90], 'home' => ['CZK' => 299, 'EUR' => 11.90]],
            'EU3' => ['countries' => ['NL', 'BE', 'LU', 'IE', 'DK', 'SE', 'FI', 'EE', 'CY'], 'point' => ['CZK' => 399, 'EUR' => 15.90], 'home' => ['CZK' => 575, 'EUR' => 22.90]],
        ],
        // countries where only one kind exists
        'only' => ['AT' => 'home', 'LU' => 'home', 'IE' => 'home', 'CY' => 'point'],
        // weight of the parcel → what is added to the zone price; the last band a zone may use is its limit
        'bands' => [
            ['up_to_g' => 2000, 'CZK' => 0, 'EUR' => 0],
            ['up_to_g' => 5000, 'CZK' => 50, 'EUR' => 2],
            ['up_to_g' => 15000, 'CZK' => 100, 'EUR' => 4, 'zones' => ['CZ']],   // heavier than 5 kg: Czechia only
        ],
        // a piece bigger than this cannot be sent at all (it can only be picked up in person, when the farm offers that)
        'limits' => ['longest_mm' => 700, 'sum_mm' => 1200],
        // the parcel weighs what the print weighs plus the box, rounded up to this step
        'packaging_g' => 60,
        'weight_step_g' => 50,
    ],

    /*
     * VAT of the print by where it is delivered. null = the farm's own rate (settings.vat_percent, Czech VAT).
     * Until the yearly B2C turnover into other EU countries passes 10 000 €, Czech VAT applies everywhere. After
     * that (OSS) put the customer country's rate here: by zone, or by country code, which wins over its zone.
     */
    'vat_rate' => ['CZ' => null, 'SK' => null, 'EU1' => null, 'EU2' => null, 'EU3' => null],

    /*
     * Packeta carriers. Countries of Packeta's own network take the id of the pickup point as the address; anywhere
     * else the parcel goes to a partner carrier: `addressId` is the carrier's id (plus the carrier's code of the
     * point for a pickup point).
     *
     * `packeta_home_carriers` and `packeta_point_carriers`: country → carrier id. What is written here wins. A country
     * that is missing is looked up in the carrier list downloaded by `php artisan matplace:packeta-carriers`
     * (storage/app/packeta_carriers.json), choosing by `packeta_prefer`; `--suggest` prints the map to paste here.
     * A country with no carrier known either way is simply not offered.
     */
    'packeta_carriers_file' => env('PACKETA_CARRIERS_FILE', storage_path('app/packeta_carriers.json')),
    'packeta_internal' => ['CZ', 'SK', 'HU', 'RO', 'PL'],
    'packeta_home_carriers' => ['CZ' => 106, 'SK' => 131, 'DE' => 111, 'AT' => 80],
    'packeta_point_carriers' => [],
    // the cheapest partner of the price list per country: the first carrier whose name holds one of the words wins
    'packeta_prefer' => [
        'ES' => ['point' => ['MRW'], 'home' => ['Correos']],
        'DE' => ['point' => ['Hermes'], 'home' => ['Hermes']],
        'FR' => ['point' => ['Mondial Relay'], 'home' => ['Colis Priv']],
        'IT' => ['point' => ['Punto Poste'], 'home' => ['HR Parcel']],
        'PL' => ['home' => ['DPD']],
        'HU' => ['home' => ['Packeta', 'Home']],
        'RO' => ['home' => ['Packeta', 'Home']],
    ],

    'payments' => [
        'gateway' => env('FARM_PAYMENT_GATEWAY', 'stripe'),   // stripe | fake
        // the smallest amount the gateway takes (Stripe: about 0.50 USD): a shortfall under it is charged as this much and
        // the rest stays as credit (the page says so under the button)
        'min_charge' => ['CZK' => (float) env('FARM_MIN_CHARGE_CZK', 15), 'EUR' => (float) env('FARM_MIN_CHARGE_EUR', 0.5)],
        // the hard switch over the farm's setting `auto_reprint_start` (docs/AL.md §25): false here = nothing is ever printed
        // again on its own, whatever the admin's setting says
        'auto_reprint' => (bool) env('FARM_AUTO_REPRINT', true),
        // money of an order paid by card goes back to the card when the order fails or is cancelled; off = as credit
        'auto_refund' => (bool) env('FARM_AUTO_REFUND', true),
        'stripe' => [
            'secret' => env('STRIPE_SECRET_KEY'),
            'publishable' => env('STRIPE_PUBLISHABLE_KEY'),
            'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        ],
    ],
];
