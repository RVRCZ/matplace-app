# AX: Trophy (`/tools/trophy`), round 1 (2 Dec 2026) and round 2 (3 Dec 2026, §8)

A figure on a base with a name plate, alone or as a series with names. Brief: `docs/prompts/trofej.md` (owner), `docs/prompts/trofej-kolo1.md` (build).
No new engine: it assembles the figure generator (photo), the pedestal and stability (docs/X.md, docs/AF.md §10), the faceted style and the automatic colours
(`engines.paint.auto_palette_lowpoly`: gold figure, black base, gold name), the fixed statue prices (docs/AN.md, `StatuePrice`) and the binding price before the slice (§27).

## 1. The page

`resources/views/tools/trophy.blade.php`, `_trophy_drop.blade.php`, `resources/js/calc/trophy.ts` (module `trophy` of `tool_page.ts`). The window in the viewer takes three equal ways in:
a photo (person or animal, the figure generator as on `/tools/figure`/`pet`), one of six ready-made figures, a model file of the customer's own (STL/3MF/OBJ).
Tiles: style (faceted / smooth, "Hrubost"), size (height of the figure 80-200 mm, **the figure and its base together**), base (plaque, round, square, hexagon, column, none; the animal's: plaque, oval, round, none) and its height,
the inscription (two lines), the names of a series, the price. Each change of base/height/name makes a **new file from the closed figure kept beside the file (`source.stl`) without a generation**, 500 ms after the last touch.
For a figure from a photo, style and size are made with the generator again only on the visitor's word ("Vytvořit znovu z fotky", counts as another generation). After a make the stage shows the coloured twin
(`print_uuid`, `paintGroups`) with flat facets for the faceted style.

Colours: only the automatic ones (gold figure, black base, gold name). `ModelPainter::auto` has no per-file palette choice, so the colour tile is a note, not a picker. Not built: name side for a figure from a photo that is a person (animals keep the generator's `name_side` default), wrapping of a long name onto two lines.

## 2. Ready-made figures (round 1; superseded by §8.2)

`engines/python/trophy_figures.py` (trimesh + manifold3d; no OpenSCAD on the PC) makes `resources/trophy/{ball,cup,star,medal,bicycle,runner}.stl` + `.png`; `App\Domain\Tools\TrophyGallery` lists them. All are ~100 mm tall, one watertight
body on a flat bottom at z = 0, under 1 MB. The runner is built of round limbs (radius 4-6 mm, a chest of 17 mm, a flat foot), the bicycle of tyres (7 mm), tubes of 5-6 mm and spokes of 3.4 mm: nothing is a wire. Run the script again after a change.

## 3. Trophy and series: data

* `TrophyMaker` (`origin tool`, `origin_ref trophy`, `tool_params.trophy = {figure, upload?, pedestal, pedestal_h, name, dedication, style, faces, target_mm, plaque_w}`): `fromGallery`, `fromFile` (customer's model), `remake` (from `source.stl`).
  The engine path is the one of a generated figure (`mesh_tool.py normalize` with `pedestal`, `height`, `ped_h`, `source_out`, `parts`); `ModelPainter::process` makes the coloured twin.
* A figure from a photo is the generator's own file; its other bases are `PedestalChanger::change/changePet` (api `POST api/trophy/{file}/base` chooses by the kind of the file).
* **Text fit** (`GET api/trophy/fit`): measured by the real width of the text in the font of the models (`engines/python/text_fit.py`, `shape2d.text`, Montserrat at its boldest), cached an hour per text. A line is set at 4 mm capitals when the plaque can grow for it, down to 3 mm at the widest face (130 mm, `TrophySeries::FACE_MAX_MM`); the plaque (`plaque_w`, `mesh_tool.pedestal_mesh` takes `extras.plaque_w`, it only grows) is as wide as the longest line of the series needs, the same for every piece.
  A line also may not be over 24 characters (40 for the second line). The page asks once per edit (debounce 300 ms) and marks the line red and blocks the button; the server (`series/piece`) refuses what does not fit (422 `name_too_long`). `plaque_w` is not supported on the animal's plaque (`pet_kind`).
* **Series** (`TrophySeries`): the page makes the pieces one by one (`POST api/trophy/series/piece {file, token, name, dedication, plaque_w}`; the figure is not generated again; each piece = a file + its coloured twin, both marked `tool_params.trophy_series = token`, `trophy_piece = {name, dedication}`), then `POST api/trophy/series/order`.
  Max 50 pieces. Identical lines are one piece with copies.

## 4. Price

* 1 piece: the fixed price of its size (`StatuePrice`; trophy files count as `figure`; the order says `price.statue`).
* 2 or more: the **computed** print price of the pieces (the order's own `priceFor`, no fixed price: `StatuePrice::forOrder` returns null for a file of a series), and `price.series = {pieces, tier_total, discount, inquiry}` where `tier_total` is the fixed price of the size × pieces and `discount = tier_total - computed` (never negative).
  `GET api/trophy/{file}/quote?copies=1,1,2` returns the same for the page (`OrderService::quoteForFile` now also returns `series`); for one name with N copies it is exact to the crown against the order, for several names it is the sum of the quotes of the pieces (their names change grams by a gram or two; the orders are priced on their own file).
* Computed >= fixed: **inquiry** (`inquiry: true`): no discount to give. `series/order` answers 422 `series_inquiry`; the page shows "U této série vám cenu pošleme do 1 pracovního dne" and an e-mail form (`series/inquiry`) -> `OrderFlow::alertAdmin` to the operator with the lines and the file uuids. **Deviation from the brief:** no order is created for an inquiry (there is no way for the operator to put a price on a waiting order: `overrideByAdmin` sets slicer overrides, not a price), so nothing can be paid by mistake; the operator answers by e-mail.
* The daily limit of orders (`daily_slices_per_user`) counts a series once (`create(..., carry['series'])`).

## 5. The order of a series: the fallback is implemented, not the one order by parts

**What is built:** every distinct name is one ordinary painted order (`copies` = pieces with that name, a normal painted one-plate print on a machine with a spool changer), made together by `TrophySeries::orders`; the note says "Série trofejí, kusy a-b z N: jména (série xxxxxxxx)" and the pieces carry the series token. The customer pays each order (colour, delivery) on its own page, and each order has its own parcel.

**Why not one order by parts with a painted plate per piece (§C.3 of the brief), exactly where it breaks:**
* `PrepareFarmOrder::prepareOnePlate` (≈ l. 940-1100) puts ALL parts of the order on ONE plate with ONE filament per part spool (`$filamentOf`, `$index`, `$skeleton = $order->partPlates()`): there is no notion of a plate that holds a group of parts, and no notion of a part with several filaments (a piece is figure + base + name in three colours). The only other by-parts path, `prepareParts`, makes one plate per part from ONE spool.
* `OrderService::partStl($file, $part)` gives one single-colour STL per part (`files/<uuid>/parts/<part>.stl`); `part_plates` rows carry a single `slot_id`/`color_id`. For a painted piece each plate would need its `.parts` colour map applied (as `prepareOnePlate` does for a painted 3MF with `PaintedColors::painted`, which takes the whole file, not a part).
* `OrderFlow::pay` (l. 127) refuses `painted_one_plate` for by-parts + painted; `OrderController` l. 1391/1619 offer "in one colour" on that failure.
* What would have to be written: part rows `piece_n` with a colour map; in `prepareOnePlate` a grouping `plate => [parts]` and a per-part filament list; a trophy-series exception in the pay check; tests with a real multi-colour slice. This touches the slicing of every multi-colour plate and cannot be verified here (the slicer in tests is fake, and the prime tower of a multi-colour plate is being fixed on `fix/prime-tower-room`: `towerSpot()`/`copiesPlan` were not touched). It was judged too deep for round 1.

**Needs the prime-tower fix:** a multi-colour (painted) plate of a series order can fail on a machine with a changer ("Prime tower is partially outside the printable area") until `fix/prime-tower-room` lands. This applies to every painted trophy, single or series.

Open: one payment/one parcel for a series (a payment over several orders, or the by-parts path above).

## 6. Not built (round 2, brief §3)

Stepped plinth, column variants, two-colour marble, a club logo as a relief on the plate, more ready-made figures.

## 7. Tests

`tests/Feature/TrophyTest.php`: the page in three languages without bare keys; the six figures closed, one body, on z = 0; a ball becomes a gold/black/gold trophy without the generator; the customer's model goes to an order; 1 piece = the fixed price (= the order); 3 pieces = the computed price and
`discount = fixed x 3 - computed` (= the order); no discount -> inquiry, no order, a mail; 3 names from one generation (one `GenerationRequest`, three pieces, three orders, the daily limit counted once); the text fit by real widths; a too-wide line and 51 pieces are refused.

## 8. Round 2 (3 Dec 2026)

The owner: "trophy bases are mostly square and 30 mm high by default; the ready-made trophies must be more elaborate, generate them with Tripo or Meshy; add a text field to generate from words and an animation while generating", then "about twenty figures for more sports".

### 8.1 The square base, 30 mm

* `TrophyMaker::TYPES` starts with `square` (`DEFAULT_TYPE`), the page ticks it and lists it first; `DEFAULT_PEDESTAL_MM = 30`. `TrophyMaker::clean`: **no** `pedestal_h` in the options = 30 mm; `pedestal_h` 0 or null = the automatic height (the slider at its far left, "automaticky"; the page now always sends the value). A trophy made earlier keeps what it was made with (its state has the key).
* Under a trophy (`extras.trophy`) the square base is a **plinth like the plaque** (`mesh_tool.trophy_plinth`, the plaque's own branch of `pedestal_mesh`: foot, cap, the name and the second line raised on the front of the waist, `plaque_w`, the text fit of §3), only with the same side all round (the wider of the two the plaque would have). `TrophyMaker::NAMED = [square, plaque, round]`; a plinth with lines is at least 8 mm high. Without `trophy` the square base is the low stepped one it always was (figure and bust pages untouched).
* The **round base** of a trophy carries both lines too (the owner, 3 Dec 2026, later the same day): a turned cylinder with the plinth's foot and cap, the lines raised 1.2 mm on its waist and **truly wrapped** round the front (`Manifold.warp`, not a flat plate) over the arc that reads from the front (`ROUND_ARC_DEG` = 120 degrees). The same fit check by the real width of the text: the arc is as long as the lettering of a face `plaque_w` wide (`R >= 0.86 x plaque_w / arc`), so `TrophySeries::plan` holds unchanged (4 mm capitals when the cylinder can grow, down to 3 mm at the widest, 53 mm of radius, then refused). The colours: `bent_name_outline` + `face_parts` find the wrapped letters triangle by triangle (unrolled round the axis), so the base is black and the lines gold like on the square one. `text_wrapped` in the report and in `tool_params`.
* A person from a photo made on this page: the page sends `tool=trophy` with the photo, the generation keeps `description.trophy`, `GenerateModel` and `PedestalChanger::change` pass `trophy` to the engine and take both lines for the square and the round base (`PedestalChanger::lined`). An animal keeps its own bases (plaque first).
* **A whole statuette stands on its own bottom** (`extras.seat = "bottom"`, `mesh_tool.bottom_seat`, sent by `TrophyMaker` for a ready-made figure, a model of the customer's own and a figure from words). Before, the seat of a generated chest (`seat_of`: the level where the section reaches half of its widest in the lowest 35 %) was used for these too and sank a ball by a fifth and a runner to the knees into the base. Now the base starts at the lowest plane (it reaches 2 % of the size into the figure to join), is centred under the whole figure, and the height asked for is the height made (30.0 mm, before 32-36). The stability rule and "the plinth reaches 25 % beyond the figure" are as they were.

### 8.2 Ready-made figures: generated once

`scripts/trophy_gallery.py` (`generate`, `build`, `check`, `sheet`; the head of the file is the manual). `generate` sends the text-to-model request the app itself sends (`TripoGenerator::fromText`: geometry only, detailed; 30 credits a figure; the key is read from `.env`) and keeps the raw GLB in `storage/app/trophy_gallery/` (not in git). `build` runs it through the app's own mesh pipeline: `mesh_tool.py normalize` (clean, solid: one closed body, mm, Z up), three quarter turns (Tripo's models look to +X, the front of ours is -Y), the lowest 2 % cut flat, the thinnest carrying place measured at 80 mm of height (`pet_kind.thinnest`) and, under 2.5 mm, the figure grown (`pet_kind.thicken`), thinned to 60 000 triangles by `decimate_tool.py` (deviation p99 about 0.01-0.03 mm), set 100 mm high on z = 0, and the gold 300 px picture drawn by the renderer of round 1. `engines/python/trophy_figures.py` (the figures of primitives) is superseded and kept for that renderer.

Made on 3 Dec 2026: 24 figures from 27 generator tasks (one each; tennis and pool two: a racket of thin strings, a rack lying flat; one more for the bicycle alone of the first six, replaced by the cyclist). Grown for the 2.5 mm rule: cup, medal, hockey, hockey_goalie (`--grow 0.7`), golf (`--grow 0.4`), minigolf, floorball, cyclist, skier, fishing. `python scripts/trophy_gallery.py check` prints the state of every file.

`TrophyGallery::KEYS` is the list (cup, star, medal, ball and the sports); a key whose files are missing is not offered; `ALIASES` keeps `bicycle` (round 1) working as `cyclist`. The prompts ask for an award statuette in one solid piece, thick parts, no base; the generator still gives a cup, a star, a medal and a ball a small foot of their own, which stands on our base. The window lists the figures in a grid that scrolls on its own, with a search field (by the name, accents or not).

### 8.3 The figure described in words

The fourth way of the window ("Popište figuru", 3-200 characters): `POST api/generate {prompt, tool: "trophy", target_mm}` is the ordinary text generation (`GenerationService::fromText`: the daily free limits, their answers, the reuse of the same words) with the words led by `TrophyMaker::TEXT_PREFIX` (`textPrompt`). When it is done the page asks `POST api/trophy/make {generation: token, …options}`: `TrophyMaker::fromGeneration` puts the base under the generated model like under a model of the customer's own (`tool_params.trophy.figure = text`, `generation = token`); the trophy belongs to the asking visitor whoever the (shared) generated file belongs to. From then on it is a made trophy: style (faceted too), size, base, lines, series and price need no generator.

### 8.4 The animation

While the generator works (a photo or words) the viewer shows the logo of dots (`particles.ts`, as on the figure and part pages) with the phase and the percent of the generation; the model is drawn under the dots and they fade when it stands there. On a failure the dots scatter (`fail()`), the window of the ways comes back with the reason in its line (over the viewer when a model is already on the stage).

### 8.5 Tests (added to `tests/Feature/TrophyTest.php`)

The defaults in `TrophyMaker::clean` and in the page (square ticked and first, the slider at 30, 0 reachable); a cup on the default base: square, 30 mm, both lines, a quarter beyond the figure, closed, three colours, the automatic height still there; every key of the gallery has its STL and picture, is closed, one body, on z = 0, 100 mm, at most 150 000 triangles; the old key `bicycle`; a hockey player on the round base: 30 mm, both lines wrapped, one closed body, the letters a colour part of their own; words -> a text generation with the prefix -> a faceted trophy of the asking visitor, the daily limit (429) and the length; a person from a photo with `tool=trophy` on the square plinth with both lines.

## 9. Round 2, the owner's two follow-ups (3 Dec 2026)

### 9.1 The fixed price goes by the height of the figure

* **The size is the figure's own height.** `TrophyMaker` sends `figure_height` to the engine: the model is scaled so that the figure above its base is `target_mm` high ("Výška figury") and the whole base comes under it (`mesh_tool` normalize, `under`). 120 mm on the 30 mm base is 150.0 mm in all. Before, the figure **and its automatic base** together were the size (a "120 mm" figure was about 104 mm), and §1's "the figure and its base together" described that; the page's note already said "the height of the figure alone".
* `StatuePrice::trophyFigure($file)`: the height of a trophy's figure without its base. A trophy of the trophy tool says it (`tool_params.trophy.target_mm`, authoritative); one without that word, and a person from a photo made on the trophy page (`description.trophy`), is measured: `bbox.z - pedestal_h_mm`. `forOrder` takes that (times the order's scale) as the size of a trophy; the 30 mm base no longer moves a trophy a tier up. A series measures its discount against the same tier (`forOrder(..., true)`). A bust, a figure and a pet of the other pages are priced by their longest side as before.
* A trophy made before this (round 1, on production) keeps its stored `target_mm`, which was its total height then: its price does not change.

### 9.2 The description goes to the generator in English

`GenerationController::store` with `tool=trophy`: `TrophyMaker::english($words)` asks the app's translator (`App\Engines\Translate\Translator`, the service of the catalogue and the colour names; `ai_calls.kind = trophy_prompt`) for the words in English, the language found out by it; English words come back as typed. The generator's prompt is `TEXT_PREFIX` + the English words; the words as typed stay in `description.trophy_words` of the request and in `tool_params.trophy.words` of the trophy. The translator not set up or failing (an exception): the words go on as typed, as before. The translation runs inside the request that starts the generation (one short call).

Tests: `test_the_fixed_price_is_by_the_height_of_the_figure_not_of_the_figure_and_its_base`, `test_a_czech_description_reaches_the_generator_in_english_and_as_typed_when_the_translator_is_down`.

## 10. The figure stands on the plinth, the plinth follows the feet (3 Dec 2026)

The owner, a table tennis player on the default base: "vidím zabořené boty do podstavce a podstavec je na trofej velký" (113 x 113 mm under a 120 mm figure).

* **Nothing of a whole statuette is cut or sunk** (`seat = bottom`): `clean_level` (the cut of a generated chest's torn end, up to 8 % of the height) is not run for it, and the base reaches only 0.8 % of the size (0.6 mm at least) into the figure, before 2 %. The soles of the shoes stay on top of the plinth.
* **The plinth follows what stands on it**: `contact_xy` = the lowest tenth of the figure measured each way from the base's centre plus a rim of 3 % of the height, `plinth_min` = the side the stability rule asks (a quarter of the height, `TROPHY_MIN_SIDE`, the owner's word the same evening; or the reach of the centre of mass plus an eighth of the height). Width and depth are each the largest of contact, stability, `TROPHY_PLINTH_SHARE` (0.6) of the figure's footprint that way, and `plaque_w`. The old floor of 125 % of the whole footprint is gone.
* **Square stays square while the two sides are within 50 %** (`TROPHY_SQUARE_WITHIN`); a wide stance, a bicycle or a pool player gets a rectangle (player 99 x 63, cyclist 137 x 53, before 113 x 113 and 170 x 170). The round base follows the same floors (the radial reach of the feet, six tenths of the figure, the stability): a cup 147 mm wide stands on 88 mm, before 188.
* `plinth_mm` [width, depth] of the waist is in the report and in `tool_params`.
* **The price at once**: `TrophySeries::quote` prices the plain file while the coloured twin is still in the queue (the page asked seconds after the trophy was made and showed "Cenu teď nejde určit").

## 11. Variants of every sport, the gallery first, the question about the lettering (3 Dec 2026)

The owner: "oprav tenistu, pálku má špatně, a nech vygenerovat pro každý sport aspoň 5 variant", "kvalitní trofeje"; then, with a screenshot of the window of four equal ways, "ty připravené trofeje budeme nějak muset upřednostnit"; "až si zákazník vybere trofej, ještě neví, že si na ni může nechat něco napsat" and "vybere trofej a hned se ho to zeptá na nápis na podstavec a vysvětlení, že to lze později změnit".

### 11.1 The figures

* **Keys.** A sport is one of `TrophyGallery::KEYS` as before. Its first figure is `<key>` (the file of round 2; old links, `ALIASES` and stored trophies are untouched), the others are `<key>_2` … `<key>_n` (`MAX_VARIANTS` = 12; numbers need not be without gaps). `TrophyGallery::variants($key)` lists the figures of a sport that have both files, `figures()` all of them, `sport($figure)` the sport of a figure, `resolve()` / `accepted()` take a variant like any key (`football_1`, `football_02`, a number without its files: null). `keys()` is still "the sports whose first figure has both files". `tool_params.trophy.figure` keeps the exact variant. The picture route takes digits (`/tools/trophy/figure/football_3.png`); `tiles()` gives one tile a sport with `variants` (key + picture, the picture's address carries `?v=` of the file so that a figure made again is not shown from the browser's store).
* **The route: a concept picture first, then image-to-model** (`scripts/trophy_variants.py`; the head of the file is the manual). Tried on two figures before the rest (a table tennis forehand, a woman's tennis stroke), each made both ways:
  * *text-to-model* (round 2, 30 credits): the table tennis player came out well (bat in one hand, away from the body: it is the new `table_tennis`), the tennis player with a racket of thin strings despite the words, both hands on it and standing sideways to the front;
  * *words -> a picture of one bronze statuette (Gemini `gemini-2.5-flash-image`) -> Tripo image-to-model* (40 credits, the same model `v3.1-20260211`, geometry only, `geometry_quality: detailed`): the racket head a solid plate with an engraved grid as the picture shows it, the figure looks where the camera of the picture stood (so the front is known: three quarter turns, as in round 2), a sturdier, more sculptural body.
  The picture route was taken for all variants: the pose, the hands, the equipment and the clothes are **looked at before the 40 credits are spent**, and a wrong picture costs next to nothing to make again (about a quarter of the first pictures were: naked or body-builder figures until the words said "fully dressed in the sport's clothes, not a bodybuilder", mannequin heads until they asked for a face, a baseball bat for a minigolf putter, a base under the figure, a paddle in front of the belly, objects much wider than tall). Tripo then follows the picture closely. The developers' pages of Tripo list no newer high-precision geometry model than H3.1 (`v3.1-20260211`); P2 is the low-poly one.
* **What was made:** 105 Tripo tasks (2 text-to-model and 2 image-to-model of the trial, 101 image-to-model after it), of them 97 variants kept. Thrown away after the model was seen: a footballer with a bare muscular chest, a podium whose wreath came as a separate body, a sprinter in the blocks (bare chest, 120 mm wide), a skier whose skis over the head became a log, an angler seen from the side, a tennis player in the ready position (bare chest; tennis has five without him). The credits: 13 435 before, 9 040 after (4 395; the 105 tasks account for 4 180, the key is shared with the site's generator on this PC). Every sport has five (table tennis six) figures (121 in all). Among the variants of every sport with people there is a woman; the objects got other classic shapes (a tall cup, a cup with a lid, a bowl, a cup with a star; a star on a swoosh, in a wreath, three stars, a shooting star; a laurel wreath, a medal with a star, a shield with laurel, a rosette; a ball on a column, the golden boot, a ball in laurel, a goalkeeper's glove; king, queen, rook, bishop; three darts, a board in laurel; a strike, a pin with a ball and a star; the eight ball with cues, the rack; a leaping pike and carp).
* **The table tennis player** (`table_tennis`) is a new figure: a forehand stance, the bat in one hand, held by its handle beside the body. `tennis` (the serve with the racket as a solid plate) stays.
* **The build** is the one of round 2 (`trophy_gallery.build`, called by `trophy_variants.py build <name>`): one closed body, the lowest 2 % cut flat, 2.5 mm at 80 mm of height (grown otherwise), 60 000 triangles, 100 mm, front to -Y. `trophy_variants.py stand` prints for every file the footprint (the lowest tenth), how far the centre of mass lies outside the box of the feet, and the thinnest carrying place; `closed` is the same for the test, in one run. 25 variants were below 2.5 mm (sticks, clubs, cues, ski poles) and were grown by 0.25-0.9 mm all round. `pet_kind.thicken` does that over the whole body and softens it: the faces and the folds of `hockey_2`-`_5`, `hockey_goalie_5`, `floorball_4`, `floorball_5`, `golf_2`-`_5`, `minigolf_2`, `_3`, `_5`, `skier_2`-`_5`, `pool_2`, `pool_3`, `cyclist_2`, `fishing_2`, `_3`, `_5` are plainer than those of the rest (more triangles do not help: the thin place is in the model, not in the thinning). Growing the thin parts alone would keep the detail; not done in this round. Where the generator left the ball (or a star) beside the figure as a body of its own, the build would keep the figure alone: `trophy_variants.py join <name>` moves the loose body to bite 1.5 mm into the main one and unites them (`football_2`, `floorball_2`, `floorball_5`, `volleyball_3`, `skier_5`).
* **The pictures of the tiles** of all figures (the 24 of round 2 too) are drawn again by a depth-correct renderer (`trophy_variants.splat`: points of the surface with their normals, the nearest of each pixel; matplotlib's painter sort tore thin parts): the figure fills the 300 px square, a palette PNG of about 15 kB. `trophy_variants.py thumbs` draws them again, `sheets <prefix>` makes the contact sheets.
* Raw models, concept pictures and the log (`variants.jsonl`: every concept's words, every task) stay in `storage/app/trophy_gallery/` (not in git).

### 11.2 The window: the gallery first

`tools/_trophy_drop.blade.php`. The ready-made trophies are the window's main thing: "Vyberte si trofej", the search beside the heading, then **one tile a sport** (3 a row on a phone, 4 on a tablet, 6 on a desktop; a small number says how many figures the sport has). Under them a line "Nebo z fotky, z vlastního modelu, podle popisu" and the three other ways as compact cards (`<details>`: a click opens the photo, the file or the description with the controls they always had; a photo dropped on the window opens its card). On a phone the viewer is 46 % of the screen high, too low for the gallery: until the first model stands there the canvas gives way and the window is as tall as its tiles (`trophy.ts`, the classes `max-lg:*` put on `#tool-empty`), so the page scrolls and there is no small box scrolling inside.

### 11.3 The question about the lettering

Whatever the way, the window asks **once, before the trophy is made**: "Co má být na trofeji napsáno?" (`#trophy-ask`): the two lines with their examples as placeholders (24 and 40 characters, as in the panel), "Pokračovat", "Bez nápisu" and the line "Nápis můžete změnit i potom, kdykoli před objednáním." (nothing is promised after the order). For a ready-made figure the same step shows the sport's figures (`#trophy-variants`, the first one chosen): a click on a sport, perhaps another figure, the lines, Enter. For a photo, a model file and a description the question comes before the work starts (the answer is needed by the first request).

* "Pokračovat" puts the lines into the fields of the panel, has them measured like there (`GET api/trophy/fit`; a line too wide for the widest plaque is said in the step and nothing is made) and goes on: the lines travel with the **first** make request (`name`, `dedication`, `plaque_w`; for a photo `pedestal_name`, `pedestal_dedication`), so the trophy comes with its lettering in one go. Enter in the first line moves to the second, Enter in the second goes on.
* "Bez nápisu" makes the trophy without a line. Then, and only then, a small chip at the base says "Sem přijde váš nápis – napište ho vlevo" (on a phone "… níže"), the cursor goes to the first line of the panel (not on a touch device: no keyboard pops up), and the chip goes for good once a line is typed or it is closed.
* **No sample text ever goes into the model**: the examples are placeholders, the fields start empty, and a trophy without a line is ordered like any other.
* **The lettering is step 1 of the panel** (Nápis → Styl a velikost → Podstavec → Série se jmény): its card is headed by the same question and says "Nápis je vystouplý na přední straně podstavce, zlatý, a je v ceně."; this is where it is changed later.

Texts: `lang/src/trophy_variants.json` (cs, en, es), merged by `scripts/lang_add.py`.

### 11.4 Tests (added to `tests/Feature/TrophyTest.php`)

`test_every_sport_has_at_least_five_figures_and_each_is_a_closed_statuette_on_the_bed` (every sport at least five figures; every figure closed, one body, on z = 0, 100 mm, 20 000-150 000 triangles, a 300 px picture; names that are not figures are refused), `test_a_variant_makes_a_trophy_with_the_lines_typed_in_the_window_and_keeps_its_key` (`football_3` with both lines on the default base: 120 + 30 mm, the key kept; `cup_2` without a line: a trophy with its price; `football_99`, `football_1`, `nope_2`: 422), `test_the_window_puts_the_gallery_first_offers_the_variants_and_asks_for_the_lettering` (cs, en, es: the gallery before the other ways, one tile a sport with its variants, the question with its texts and limits, no field with a text of its own, the lettering before the style in the panel, the chip).

### 11.5 Open

* Every figure was looked at on the contact sheets (front view only); none was printed. The thin free-standing parts (hockey and floorball sticks, golf clubs, cues, ski poles, the racket necks) hold the 2.5 mm rule at 80 mm but are the first to break at the smallest size.
* Two figures on one foot (`runner`, `runner_4`: `stand` prints the centre of mass 5-7 mm outside the foot) have the centre of mass outside the foot: they stand because the plinth is fused to them (§10), the ankle carries the figure.
* The window, the question and the chip were walked in a browser on a private copy of a development database with a synchronous queue (a ready-made figure with lines, and without); the photo, the file and the description behind the question are covered by the page's code and the feature tests, not walked by hand.
