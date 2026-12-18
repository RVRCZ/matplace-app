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
6. 12. 2026 Roman: výchozí styl hladký. The smooth style is the one chosen when the page opens (first of the two tiles) and the one a request
naming no style gets (`TrophyMaker::DEFAULT_STYLE`, `clean()`; until then the faceted one). The faceted style stays one click away (`style:
lowpoly`); a figure from a photo goes to the generator as `smooth` (a person's figure: no style named, as always; an animal: `realistic`).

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

## 4. Price (superseded for 2+ pieces by §19: pieces × the band, one order)

* 1 piece: the fixed price of its size (`StatuePrice`; trophy files count as `figure`; the order says `price.statue`).
* 2 or more: the **computed** print price of the pieces (the order's own `priceFor`, no fixed price: `StatuePrice::forOrder` returns null for a file of a series), and `price.series = {pieces, tier_total, discount, inquiry}` where `tier_total` is the fixed price of the size × pieces and `discount = tier_total - computed` (never negative).
  `GET api/trophy/{file}/quote?copies=1,1,2` returns the same for the page (`OrderService::quoteForFile` now also returns `series`); for one name with N copies it is exact to the crown against the order, for several names it is the sum of the quotes of the pieces (their names change grams by a gram or two; the orders are priced on their own file).
* Computed >= fixed: **inquiry** (`inquiry: true`): no discount to give. `series/order` answers 422 `series_inquiry`; the page shows "U této série vám cenu pošleme do 1 pracovního dne" and an e-mail form (`series/inquiry`) -> `OrderFlow::alertAdmin` to the operator with the lines and the file uuids. **Deviation from the brief:** no order is created for an inquiry (there is no way for the operator to put a price on a waiting order: `overrideByAdmin` sets slicer overrides, not a price), so nothing can be paid by mistake; the operator answers by e-mail.
* The daily limit of orders (`daily_slices_per_user`) counts a series once (`create(..., carry['series'])`).

## 5. The order of a series: the fallback is implemented, not the one order by parts (superseded by §19: one order, the pieces child orders)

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
* The **round base** of a trophy carries both lines too (the owner, 3 Dec 2026, later the same day): a turned cylinder with the plinth's foot and cap, the lines raised 1.2 mm on its waist (half of it sunk since 6 Dec 2026, §21) and **truly wrapped** round the front (`Manifold.warp`, not a flat plate) over the arc that reads from the front (`ROUND_ARC_DEG` = 120 degrees). The same fit check by the real width of the text: the arc is as long as the lettering of a face `plaque_w` wide (`R >= 0.86 x plaque_w / arc`), so `TrophySeries::plan` holds unchanged (4 mm capitals when the cylinder can grow, down to 3 mm at the widest, 53 mm of radius, then refused). The colours: `bent_name_outline` + `face_parts` find the wrapped letters triangle by triangle (unrolled round the axis), so the base is black and the lines gold like on the square one. `text_wrapped` in the report and in `tool_params`.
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
* (9 Dec 2026) A person from a photo made on this page (`kind = figure`, `description.trophy`) and every whole figure of the figure tool
  now stand on their feet too: `seat = feet`, the joint of the pet's paws (1.5 % of the size, 1 mm at least), docs/AF.md §11. Before,
  they took the seat of a bust's chest and its 3.5 % joint (a table tennis player from a photo had his shoes 11.8 mm in the plaque).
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

## 12. Lettering on every base, round base with a flat plate (3 Dec 2026)

The owner: "máme kulatý podstavec s vystouplou rovnou plaketou? Nápisy by měly být možné na všech podstavcích", and the same day "hranatý s nápisem a s cedulkou mi přijdou stejné".

### 12.1 The bases

`TrophyMaker::TYPES = [square, plaque, round, round_plate, hexagon, column, none]`; `TrophyMaker::NAMED` is every one of them but `none`. The three new lettered bases are built by `mesh_tool.lettered_plinth` (`TROPHY_LETTERED`), only under a trophy (`extras.trophy`); `trophy_plinth()` answers for them too, so the height asked for is the height made (30 mm by default) like on the square plinth.

* **`round_plate`, "Kulatý s plaketou"**: the turned round plinth of §8 (foot, cap) with a flat plate on its front: a chord of the cylinder, its face 1.8 mm out of the cylinder at its middle (`ROUND_PLATE_PROUD`), at most 0.7 of the diameter wide (`ROUND_PLATE_CHORD`), its upper corners rounded. The plate runs from the bed up to under the cap: a plate that began above the foot would hang 8 mm in the air at its ends. Both lines are raised 1.2 mm on it (half of it sunk since 6 Dec 2026, §21), flat, exactly as on the square plinth. The plate is the base's colour, only the letters are the third part. A longer line makes the plate wider and with it the cylinder (`R >= plaque_w / 1.4`). The wrapped `round` base stays as it was.
* **`hexagon`**: under a trophy a plinth with a foot and a cap, turned by 30 degrees against the figure page's hexagon so that a flat face looks to the front (-Y); both lines are raised on that face. The face is one side of the hexagon, so the hexagon is twice as wide as its face: it grows for a longer line (`side >= plaque_w`).
* **`column`**: under a trophy a turned column a little sturdier than the figure page's: a plinth, a convex moulding, a cove into a **straight shaft**, a capital flaring at 45 degrees under a rounded slab as wide as what stands on it. **The lines are wrapped round the front of the shaft** over 120 degrees, the way they are on the round plinth (`Manifold.warp`, `bent_name_outline`). The other way, a small flat plate on a square block under the column, was not taken: at 30 mm the block would need 10 mm for two lines and leave a stub of a column, the plate would be half as wide as the shaft's arc (smaller letters), and a square block under a round column is a third shape on one base. On the shaft the letters sit under the capital and above the foot, both wider than the shaft, so they are also the best protected of all the bases; they print like those of the round plinth (letters on a vertical wall, no supports).
* Without `trophy` (the figure and bust pages) the hexagon and the column are byte for byte what they were (checked against origin/main 055337e6: the same STL and the same `.parts` for both, with and without a height of their own), and `round_plate` is the plain round base (`GenerationController` takes the key only with `tool=trophy`; `PedestalChanger::TYPES` does not list it).

### 12.2 The rules they obey

* **Size**: like the round plinth of §10 (the radial reach of what stands on it plus the rim, six tenths of the footprint, the stability / a quarter of the height). For the hexagon that radius is its inscribed circle; the column's slab is that wide, its shaft is narrower by the flare and its foot wider than the shaft by 3-8 mm. `plinth_mm` is [diameter, diameter], for the hexagon [across the corners, across the flats], for the column the foot.
* **The fit of the text**: `TrophySeries::plan($rows, $target, $type)` and `GET /api/trophy/fit?pedestal=` know the widest face of each base (`TrophySeries::faceMax`, the engine's `TROPHY_FACE_MAX`): square, plaque, round and column 130 mm; `round_plate` 91 mm (0.7 of a cylinder 130 mm across); `hexagon` 65 mm (half of 130 mm across the corners). A line is refused when it is wider than 0.86 of that at 3 mm capitals: 111.8 mm, 78.3 mm and 55.9 mm of lettering. In letters of the usual width (about 2.5 mm each at 3 mm capitals) that is some 22 characters on the hexagon and 31 on the plate; on the others the limits of 24 and 40 characters come first. The series piece is checked against the base its figure stands on, and the message names that base's width.
* **Capitals**: 4 mm when the base can grow, 3 mm at its widest, as before. The hexagon is the exception: `plan` lets it grow only for 3 mm capitals (4 mm of a sixteen-letter line would make it 124 mm across under a 120 mm figure). The engine itself grows the three new bases as far as every line needs at 3 mm, without `plaque_w` (a base changed on the page before the plan arrived made a hexagon with 1 mm letters otherwise).
* **Lines never touch**: a line with accents above and a tail below is 1.45 of its capital height; in `lettered_plinth` a line is kept inside nine tenths of its band, and the two bands are centred in the room the base has (the plate, the face between foot and cap, the shaft).
* **Least heights** with lines (`TrophyMaker::MIN_HEIGHT`, the engine's `TROPHY_MIN_H`): 14 mm for the plate and the hexagon, 22 mm for the column (two lines must fit its shaft); the others stay at 8 mm. A lower height asked for is raised to it, the page's slider is not changed (it still goes down to "auto").
* **Real millimetres**: a figure wider than it is tall (the cup) is scaled up by a fifth after its base is made, so a "3 mm" capital of the older bases is 3.7 mm there and a 130 mm face 159 mm. The new bases get `extras.unit` (millimetres of the finished file per unit of the model) and say every size in real millimetres: capitals, faces, the least heights, the raise of the letters, and `text_cap_mm`, `text_width_mm`, `face_width_mm` in the report. The square, plaque and round bases are not changed by this (their files are the same as before).
* **Colours**: figure 0, base 1 (the plate too), letters 2 on every new base (`name_outline` for the flat lines, `bent_name_outline` for the column). `face_parts` got one correction for wrapped lines, the round base included: long slivers of the cylinder's wall beside a letter had their centre on the letter's edge and came out as gold streaks on the black wall; a triangle at the wall's own radius is now a letter's only when it lies in the outline towards its corners too. The geometry of the round base is untouched, only its `.parts`.
* **A person from a photo** made on the trophy page (`description.trophy`): `PedestalChanger::lined` and the least heights cover the new bases (`TROPHY_LINED`), so the change of the base and the series work there too.

### 12.3 The page: one square base, no "s nápisem"

* `TrophyMaker::OFFERED` = the types without `plaque` is what the page lists for a figure: Hranatý, Kulatý, Kulatý s plaketou, Šestihran, Sloupek, Bez podstavce (en Square, Round, Round with a plate, Hexagon, Column, No base; es likewise). Under a trophy the plaque and the square plinth are the same plinth with the same lines, so the plaque has no button of its own. The key `plaque` is still taken everywhere (make, base, series; files and links made with it keep their shape); the plaque's button stays in the page hidden for an animal's bases, where it is the first.
* The page does not read the base of an earlier file back into its buttons (it starts on the square one every time), so a file made with `plaque` has nothing to show as chosen; a remake from the page sends the button that is ticked.
* The inscription fields are open for every base but `none` (`named` in `MP_TROPHY`). The fit is asked again when the base changes and carries `pedestal`; the note under the fields shows that base's widest face.
* `trophy.base.round`, `.square` lost "s nápisem" (every base has it now); `trophy.base.round_plate` is new. `lang/src/trophy.json` says the same.

### 12.4 Tests

`tests/Feature/TrophyPlinthTextTest.php`: the types, the labels in three languages and the page's buttons (no plaque among a figure's); each new base with a hockey player or a cup of 120-150 mm and both lines: 201, ready, 30 mm, two lines of at least 3 mm inside the face, one closed body, three colour parts, a sane plinth; the base changed to each type and a series piece; a low base raised to its least height; the face limits per base and a line refused by the hexagon and the plate that the square plinth takes; `pedestal=plaque` still made; the hexagon and the column without `trophy` to the triangle what origin/main makes; a person from a photo on the new bases. In `TrophyTest` one assertion was turned round (a hexagon now keeps the name).

### 12.5 Not done

* Nothing was printed. The riskiest is the **column**: its letters are the only wrapped ones on a wall under an overhanging capital (45 degrees, 3-4.5 mm), and on a narrow shaft the 120 degree arc bends the ends of a long line away from the viewer more than on the round plinth. Next is the plate's 1.8 mm step where it meets the cylinder's foot (a sharp inner corner for the black filament).
* The height slider is the same for every base (0-40 mm); a height under the least of the plate, the hexagon or the column is raised without a word on the page.
* The older bases (square, plaque, round) still count their capitals and faces in the model's units (see "Real millimetres"); making them exact would change every file they make.

## 13. Only the thin parts are made up (4 Dec 2026)

The owner, on the report of §11 that 25 figures with a stick, a club or a cue came out soft: "zesilování jen tenkých částí", and "klidně ať použije kredity" for the figures a new model serves better.

* **Why they were soft.** `pet_kind.thicken` grows the whole body through a voxel field and smooths it: right for a clay-like miniature of a pet, wrong for a statuette whose only thin place is the stick in its hands. The face, the fingers, the laces and the folds of the jersey went with it.
* **`trophy_variants.thin_parts(m)`** makes up the thin parts alone. They are found the way `pet_kind.thinnest` measures them, on the figure at the 80 mm it is checked at and on the same grid: the body is opened with balls of growing size up to the aimed diameter (3.0 mm, then 3.4 and 3.8 when the measure still objects), and every long rod a ball cannot enter (a stick, a club, a cue, a ski pole, the neck of a racket, a tube of a bicycle, the blade of a skate, the handle of a cup) is kept with the diameter it was found at. Each is wrapped in a sleeve as much thicker as it lacks: a level of a smoothed distance field, so its ends are round and run out on the body beside the rod; along one rod the sleeve takes the most of what lies within 3 mm, or a tapering cue would be a row of beads. The sleeves are united with the **untouched** mesh (manifold), so nothing else moves. `pet_kind.thicken` and `pet_kind.thinnest` are as they were (the pet page uses them).
* **In the build** (`trophy_gallery.build(..., local=thin_parts)`; `trophy_variants.py build` passes it, `--whole` or `--grow MM` give the old growing of the whole body; `trophy_gallery.py build` is unchanged): the sleeves come **last**, after the bottom is cut and the triangles thinned, on the mesh that is written, and the bottom is cut flat once more (a sleeve round a stick that stands on the ground reaches under it). The measure fills its grid from random points and sees a part at the limit one time and not the next: the result is measured twice, up to three rounds of sleeves are put on, and `stand` over the folder is the last word. A figure with sleeves has 60 000 triangles and those of the sleeves (65 000 to 107 000; the limit is 150 000).
* **Built again from the raw models that were kept** (no credits): `hockey_2`-`_5`, `hockey_goalie_5`, `floorball_4`, `_5`, `golf_2`-`_5`, `minigolf_2`, `_3`, `_5`, `skier_2`-`_5`, `pool_2`, `_3`, `cyclist_2`, `fishing_2`, `_3`, `_5`, and of the first figures of round 2 `hockey`, `hockey_goalie`, `golf`, `minigolf`, `floorball`, `skier`, `fishing` (their raw models are `<key>_1.glb`, three quarter turns each). Every one was compared with the old file from the front and from behind and is sharper: helmets with their cages, faces, gloves, laces, the scales of the fish. **Kept as it was: `cup`** (its raw model has cracks on the bowl that the growing of the whole body had hidden).
* **Made again by the picture route** (2 Tripo tasks, 80 credits; `CONCEPTS["cyclist_1"]`, `["medal_1"]`, built with `build <key> --raw v_<key>_1.glb`): **`cyclist`** (the front wheel of the first one was an open ring; the new one is in profile with two full disc wheels, 131 mm long at 100 mm of height) and **`medal`** (a blurred numeral; the new one has the 1 in a laurel wreath, a crossed ribbon and a foot of its own; its back repeats the face mirrored).
* **Every figure of the gallery was looked at from behind** (150 degrees) once. Nothing gross: the soft backs were those of the grown figures above; `swimmer` (round 2) is a bare back and legs bent over the block; the new `medal` has a mirrored 1 on its back. The clubs of `golf_4`, `golf_5` and `minigolf_3` and the cues of `pool_2`, `pool_3` are as thick as the 2.5 mm rule makes them (a club about as thick as a wrist).
* `thinnest` also counts a thin ridge that lies on a thick body when it is long (the blade of a skate, the rim of a pad): such a ridge gets a sleeve too and becomes a rounded bead. Seen on the skates of `hockey_3` and a knee of `fishing`; small.
* **The measure is not steady.** `pet_kind.thinnest` fills its grid from random points; a figure at the limit reads 3.0 four times and 1.5 or 2.0 the fifth (`chess_3`, `table_tennis`), and `cup_3` (the handles) reads 2.0 more often than 3.0. These three are as they were in §11: sleeves made `cup_3` worse by the measure (1.5) and no better to the eye. `stand` therefore prints BAD for one or two of them on some runs. A steady measure (a fixed seed for the points, or the grid from the voxelised mesh itself) would settle it; not done here, the pet page shares the function.
* Not done: no figure was printed; `cup` keeps the soft surface of round 2 (a new model would be the way, as for `medal`).

## 14. The faceted style may not lose or cut a part (4 Dec 2026)

The owner: the rear wheel of `cyclist_4` came out cut to a chord in the faceted style. The quadric collapse can take a thin part away or flatten a disc while the volume stays within 3 %: measured at 120 mm, a good faceting keeps every point of the figure within about 1 % of its size from the new surface (0.5-1.5 mm), the bad ones were 5.6 mm (the wheel), 8.9 mm (the stick of `hockey`) and 29 mm (a dart of `darts`). `mesh_tool.shape_lost` (points of the figure against 150 000 samples of the faceted surface, `LOWPOLY_SHAPE_SHARE` = 2 % of the largest size) now refuses such a result and `lowpoly` tries twice and four times the faces before it leaves the figure smooth (`lowpoly_error` "shape N mm"). A figure with thin parts therefore gets more triangles than the slider says (`lowpoly_coarse_limit`). It applies to the pet and figure pages too.

## 15. The whole show of dots for every way in (5 Dec 2026, `fix/progress-animation`)

Until now only the photo and the description showed the logo of dots (`particles.ts`); a ready-made figure, a model of the
visitor's own and every re-make showed the small badge in the corner of the viewer. On a phone the window with the gallery is
in the flow of the page and taller than the screen, so the badge sat below it, out of sight: after "Pokračovat" nothing seemed
to happen.

* `trophy.ts` `makeFrom`, `uploadModel` and the page opened with `?from=` call `showWork`: the window gives way to the dots with
  the phase ("Skládám trofej…", "Nahrávám model…") until the trophy stands on the stage; on a phone the page goes to them.
* A re-make (another base, name, height) keeps the badge, which is in view because the model's card stays at the top of a
  phone's window; one that takes longer than `LONG_MS` (4 s) switches to the dots.
* A failure: the dots scatter, the window is back (the canvas of a phone gives way to it again: the observer works both ways
  now) and the page goes to the line that says why (`#trophy-msg`; `#tool-error` when a model already stands there). A failed
  re-make used to write its reason into the hidden window; it goes over the viewer now.
* `particles.ts` hides the input window first and scrolls a frame later: the scroll was measured while the tall gallery still
  stood there, so it ended somewhere in the panel.

Checked in a browser (Playwright, 390×844 touch and 1440×900, the make request held back; screenshots before/after in
`C:\tmp\layout\round1`), `tests/Feature/ProgressAnimationTest.php` for the pieces the scripts hang on.

## 16. Small pits in a figure: found, counted, closed (5 Dec 2026, `fix/lowpoly-pits`)

The printed trophy F26-000240 (ready-made figure `bowling`, the faceted style) had a row of small square holes round the ball.
They are in the model, and they do not come from the facets: the generator drilled finger holes into the ball of the ready-made
figure (`resources/trophy/bowling.stl`: about ten, 2.5-3 mm at the mouth, 5-6 mm wide inside, 8-10 mm deep at 120 mm, joined
inside the ball into four chambers). On the smooth figure they read as finger holes; the quadric collapse of the faceted style
turns each round mouth into a ragged square or triangular notch, and the print reads as damaged. `bowling_4` and `bowling_5`
have the same holes. The owner's decision: the ball comes out whole, with no finger holes.

`engines/python/pit_tool.py` (`detect`, `fill`, `sample`):

* **Detector.** The body as voxels (exact, 200 along the largest size), closed with a ball 4 % of the size wide; what the closing
  adds is every place that ball does not reach. In it, a voxel is "in a hole" when the body stands in at least 90 % of the 42
  directions round it. Each such core is measured: depth under the closed surface, the largest ball of air that fits, length,
  its mouths and where they look, and `alone`, the share it has of the piece the closing added there. A **pit** is blind, at
  least 2.2 % of the size deep, of some volume and a piece of its own (or a wide chamber closed in all round whose mouth opens
  into the crease beside another part). A **dimple** is the same but small (the bolt holes of a dartboard, the holes of a
  floorball): counted, never touched. Two mouths that look more than 120° apart are a hole through (a ring, a handle): never
  touched. The deep end of a crease or of a gap between two parts (between legs, behind an arm, between three balls) is not a
  hole. Every measure is a share of the figure's size, so the count is the same at 80 and at 200 mm.
* **Closing.** A pit is filled and the surface round its mouth is carried across (a membrane, so a ball stays a ball); a chamber
  that opens into a crease is filled straight out to the plane of its rim and never sideways, so the gap to the other part stays.
  The plug is joined by an exact union; the result is taken only when it is closed, has the same bodies and grew by no more than
  the plugs, otherwise the figure stays as it came (`pit_error`).
* **Guard in the build.** `mesh_tool.normalize` with `pits: fill` (`close_pits`) runs it on the closed figure before the facets
  are made and before the figure is kept beside the trophy, and once more on the faceted figure (the collapse must not leave a
  pit). The report carries `pits`, `dimples`, `pits_filled`, `pits_left`, `pits_after_facets`, `pit_depth`, `pit_error`.
  `TrophyMaker::build` asks for it for every figure but the customer's own model (a hole in that may be meant), keeps the
  numbers in `tool_params` and logs a warning when `pits_left` > 0 or the closing failed. The kept figure is marked
  `trophy.pits_checked`, so another base, name or a piece of a series does not look again. Cost: about 1-2 s of CPU for a figure
  without pits, 5-8 s for the bowling ball.

The ready-made STL files are not changed: the fix runs in the build, so nothing stored on the server needs rebuilding. Trophies
and orders made before stay as they are; a new base for an old trophy runs the guard once on its kept figure.

Measured on all 121 ready-made figures (24 sports) in both styles at the default size, figure 120 mm, faceted at 2 500
triangles (`C:\tmp\lowpoly_pits\numbers_all_figures.txt`, renders beside it): pits before the guard only in `bowling` (4 in both
styles), `bowling_4` (5 smooth, 6 faceted) and `bowling_5` (3 and 3); after it none in any figure in either style. `bowling_4`
needed the second closing on the faceted figure (one pit left by the collapse; 2 972 triangles instead of 2 500). The other 118
figures come out triangle for triangle as before. Dimples left alone: `darts` 11, `darts_5`, `medal`, `swimmer` 1 each.
What is left to see on the smooth ball is a faint ring where each hole was (the plug's skin lies 0.07 mm under the surface), and
at the two holes that look at the pin a low pad towards the pin. Not verified by a print.

`tests/Feature/TrophyPitsTest.php` (real Python: the made figure with blind holes, a hole through, a dish and a touching ball;
the bowling trophy in both styles; a figure without pits; the customer's own model).

## 17. Lettering on the other sides of the base (5 Dec 2026, `feature/trophy-sides`)

The owner: real trophies carry lettering on more than one side of the base. His example: the front "1. místo" with "Turnaj
mladších žáků 2026" under it, the back "FC Vejprnice" (the club or the organiser); the left and the right are the customer's.

### 16.1 The sides

| base | other sides | how |
| --- | --- | --- |
| square (and the old `plaque` key) | back, left, right | raised 1 mm on the flat face of the waist, like the front (half of it sunk since 6 Dec 2026, §21) |
| round | back | wrapped round the back of the wall over the same 120° as the front |
| round with a plate | back | wrapped round the wall behind the plate |
| hexagon | back | raised on the back face (the corners are left and right: no side faces) |
| column | back | wrapped round the back of the shaft |

`TrophyMaker::SIDES` and `mesh_tool.TROPHY_SIDES` say the same. Left and right are as the viewer of the front sees them (left
is the file's -X). Every side takes two lines (24 and 40 characters, as the front); one line alone is set large (two thirds of
the base's height, so "1." on a 30 mm base has capitals of about 14 mm), of two the first is the big one. A side with no line
stays plain. The front is built by the code it always was: a trophy without other sides is the same file as before, and its
stored params have no new key (`trophy.sides` exists only when a side carries something; what the engine set is
`text_sides: {side: {cap_mm, width_mm, face_mm, wrapped}}`).

All the lettering is one part: `letter_sides()` notes its outlines for `face_parts()` like the front's (a wrapped name of the
back carries its `turn` round the axis), so the order still has three rows (figure, base, "Nápis") and the automatic colours
gold / black / gold hold.

### 16.2 The limits

* The back is as wide as the front: `TrophySeries::plan()` plans its lines like a piece's and the base grows for them too
  (`plaque_w`; the lettered bases of §12 grow by themselves in the engine).
* The left and the right face of the square plinth are as deep as what stands on it needs: they do not grow. A line is
  narrowed to 86 % of its face; when its capitals would then be under 3 mm, the engine sets nothing on that side and says so
  (`sides_refused`), `TrophyMaker` / `PedestalChanger::change` throw `TrophySideRefused`, nothing is stored and the API
  answers 422 `side_too_long` with the side and its real width ("Nápis na levé straně se nevejde: strana je široká 53 mm…").
  The same for a back made without the planned `plaque_w`.
* The fit check (`GET api/trophy/fit?…&sides[back][0]=…`) refuses at once only what no face could hold (`sides.<side>.fits`).

### 16.3 The page

Under the two fields of the front: "Přidat nápis na další stranu" opens a tile with the side picker (Zadní / Levá / Pravá; only
the sides the base has), two fields and the width of that side on the trophy that stands on the stage. The viewer turns to the
side being typed (`Viewer.lookAtSide`, round the model, not over its top); a pill over the stage says "Další nápis je na zadní
straně" with "Otočit" (through the lettered sides and back to the front). A refused side is said at its fields and over the
viewer, the trophy on the stage stays, the order button waits. The page now always sends the lines of the front, empty ones
too (a line that was deleted stayed on the base: what a request does not say is kept).

### 16.4 The series

The name of each piece is its front; the other sides are the series' own, the same on every piece (the pieces are re-makes of
the trophy on the page, which carries them; a figure from a photo keeps them in `tool_params.sides`). The rows of a series have
no field of their own beyond "name; second line", so a place that differs per piece is not there: it would be a third field of
the row.

### 16.5 Printing

The trophy stands on the bed on its base, as before: every side is a vertical wall and its letters stand 1 mm out of it,
exactly as the front's do (the underside of a letter is a 1 mm ledge, printed without supports). Nothing new lies on the bed.

### 16.6 Tests

`TrophyTest`: the sides of the square base in the file (1 mm out of the back, left and right; a side without a line plain),
one colour part, the round base and the others with the back only, the params of a trophy without sides and a re-make of an
old one, the refusal by the name of the side and the back that grows the base, the series, the page.

## 18. A row of a series with its placing and colour (5 Dec 2026, `feature/trophy-series-places`)

The owner: a row of a series gets its own placing ("1. místo") on one side of the base, and the placings differ in colour:
gold, silver, bronze. A whole team shares a placing (and its colour).

### 18.1 The row

`name; second line; placing; colour` – only the name is needed (`TrophySeries::parse`, `rows()` in `trophy.ts`, the same rule):

| typed | piece |
| --- | --- |
| `Jan Novák` / `Jan Novák; Hráč sezóny` | as always: no `place`, no `color` key in the row |
| `Jan Novák; kapitán; 1. místo` | placing "1. místo", colour by the placing (gold) |
| `Petr Svoboda; ; 2. místo` | no second line, placing "2. místo" (silver) |
| `Karel Dvořák; brankář; 3. místo; zlatá` | the word of a colour as the last field wins over the placing |
| `Eva Malá; ; stříbrná` | a colour alone: no placing lettered |

The words of a colour are `TrophyColors::WORDS` (cs, en, es; accents and case do not matter). A placing gives a colour when
it starts with 1., 2. or 3. (`TrophyColors::fromPlace`: "1. místo", "2.", "3rd place", "1.º puesto"; not "10.", "1.5 km",
"4. místo"). "Barvy podle umístění" is one switch on the page, on from the start; off, only a colour word colours a piece.
Two rows are one piece with two copies only when name, second line, placing and colour are all the same (`groups()`).

### 18.2 The placing on the base

**In front by default** (the owner, 6 Dec 2026: "umístění by mělo být vpředu"; `TrophySeries::DEFAULT_PLACE_SIDE`): the placing is
the big first line of the plaque, the row's name and its second line go under it. The engine takes it as extras `place`
(`mesh_tool.front_lines`: `[place, name, dedication]`), stored as `trophy.place` (a figure from a photo: `tool_params.place`);
a trophy without it has no new key and its front is the very file of before (checked byte for byte on all five bases, with and
without a back). A row without a placing keeps today's front exactly.

| row | front |
| --- | --- |
| `Jan Novák; kapitán; 1. místo` | three lines: placing / name / second line, bands 0.385 / 0.335 / 0.28 of the lettering's zone (`FRONT3_BANDS`) |
| `Petr Svoboda; ; 2. místo` | two lines: the placing in the big band, the name in the small one (the two-line front of always) |
| `Karel Dvořák; brankář` | as always |

The plaque grows for the placing like for a long name (`plan()` counts it as a line of the front, `plaque_w`).

**One taller base for the whole series** (the owner, 6 Dec 2026: three lines on the 30 mm base made the name smaller than
on two lines, and only some pieces grew). Three lines share the zone the lettering stands on (the waist between the foot and
the cap: 0.66 of the height on the square and the round plinth, 0.70 on the plate, 0.68 on the hexagon's face, the straight
part of the column's shaft) as 0.385 / 0.335 / 0.28 (`FRONT3_BANDS`, a capital is 0.72 of its band). A zone of 29 mm
(`FRONT3_ZONE_MM`) sets the placing at 8 mm capitals, the name at 7, the second line at 5–5.8, so the base is at least
`TrophyMaker::MIN_HEIGHT_PLACED` (`mesh_tool.FRONT3_MIN_H`, a test keeps the two equal):

| base | height with a placing in front | until 6 Dec |
| --- | --- | --- |
| square, plaque, round | 44 mm | 20 mm |
| round with a plate | 42 mm | 21 mm |
| hexagon | 43 mm | 21 mm |
| column | 54 mm (its shaft is the zone: less the plinth and mouldings, the capital and its slab) | 32 mm |

All are under `PedestalChanger::HEIGHT_MAX` (60 mm); a taller base the customer asked for keeps its height (the page's slider
ends at 40 mm, so on the page the series' height wins).

When **any** row of a series carries its placing in front over a name and a second line, the **whole** series stands on that
base: the trophy on the page and every piece, the ones with a placing of two lines (`Petr; ; 2. místo`) and without one too.
The page says `series_placed: true` (`trophy.ts seriesPlaced()`) with the trophy's options (`make`, `{file}/base`: the trophy
on the stage is made again as soon as the series comes to need the taller base or stops needing it) and with every
`series/piece`; nothing said = as the trophy on the page was made (TrophyMaker `trophy.series_placed`, a figure from a photo
`tool_params.series_placed`). `TrophyMaker::clean` and `PedestalChanger::change` raise `pedestal_h` to the least height (the
automatic height too: on a figure from a photo the engine's unit is only an estimate, a floor from it made 55 mm of 44);
the engine raises a base with three lines by itself only on the automatic height. A series without such a row
keeps the heights it had: no new key, the very same files (checked byte for byte against the engine of ed3d7fd2 on all six
bases with two lines, with the back/left/right lettering, a placing with no second line, a 44 mm hexagon).

The **price** follows the real base: a series is priced from the file on the page (`quote()`: its volume and bounding box,
`OrderService::quoteForFile`), which is the taller one, and the order asks the first piece, as tall. Measured on chess_3 at
120 mm, square: 236 cm³ at 30 mm, 301 cm³ at 44 mm.

Measured capitals (mm of the finished file, chess_3 at 120 mm, "1. místo / Jan Novák / kapitán", the plaque the plan asks):

| base | height | placing / name / second line | two lines at 30 mm |
| --- | --- | --- | --- |
| square, plaque, round | 44 | 8.05 / 7.0 / 5.85 | 7.1 / 5.2 |
| column | 54 | 8.2 / 7.1 / 5.1 | 6.3 / 3.4 |
| round with a plate (face 38 mm) | 42 | 5.6 / 4.0 / 5.1 | the face narrows the name the same way |
| hexagon (face 39 mm) | 43 | 5.8 / 4.1 / 5.1 | the face narrows the name the same way |

On the plate and the hexagon the **width** of the face holds the name back, not the height (as on two lines): "Jan Novák" at
7 mm capitals needs a face of 66 mm, a plate 95 mm across or a hexagon 130 mm across corners. Not widened (open, §18.6).
A piece without a placing on the taller base has its two lines in the bands of always (0.42 / 0.24 of the height): its
second line may come out taller than a name its face narrows (7.6 against 7.1 on the square).

**The other sides** on the taller base: their bands grow with the height (0.42 / 0.24 within the room), a line its face
narrows stays at the size the width allows and is never refused for the height (narrowing gives the same capital at any
height): square at 30 → 44 mm, back "Turnaj 2026 / FC Štěnovice" 6.4 / 4.9 → 6.4 / 5.8, left "Okresní přebor mládeže /
Plzeň-jih 2026" 3.1 / 4.4 → 3.1 / 5.4, right "Sezóna 2026 / TJ Sokol" 6.0 / 5.2 → 6.0 / 7.6; column 30 → 54 mm, back
5.4 / 3.6 → 6.7 / 6.1. The figure and the price rule are untouched: the pieces are still re-makes of the one figure.

What the front cannot hold is refused like a side: `plan()` refuses a placing no plaque could hold (24 characters, 86 % of the
widest face at 3 mm capitals) and `series/piece` answers 422 `side_too_long` with `side: front` ("Nápis na přední straně se
nevejde…"); the engine notes `sides_refused.front` when a line of a front with a placing would be under 3 mm capitals on its real
face (a small figure, a long placing, no wider plaque asked), `TrophySideRefused` names the front and nothing is made.

**On another side** (the page's picker: Vpředu / Zadní / Levá / Pravá; only sides the base has, `TrophyMaker::SIDES`) the placing
is that side's **first (big) line**, its second line stays the series' own (`TrophySeries::sidesWith`), exactly as before: a row
without a placing has the side as the common lettering says. On the back the placing is planned like a line of the front and
the base grows for it; on the left or the right nothing grows: `plan()` refuses only what no face could hold and the engine
refuses what does not fit the real side (§17). A base without lettering (none) or an animal's base letters no placing: it only
gives the colour. A placing takes at most 24 characters.

A row with a name and an empty second line (`Karel Dvořák; ; 2. místo`) has no second line (`series/piece`: an empty
`dedication` arrives as null; until 6 Dec it then took the second line of the trophy on the page, which with a placing in
front would have made three lines); only a piece without a name of its own takes the file's lines.

### 18.3 The colours

`App\Domain\Tools\TrophyColors`: gold `#d4a531`, silver `#c0c2c5`, bronze `#b87333` – the hex of the farm's silk gold, silver
and copper (`database/data/farm_filaments.json`). The colour is the figure's **and the lettering's** (the palette of the
painted twin is `[colour, base, colour]`, `ModelPainter::auto` reads `tool_params.figure_color`); the base stays black. All
three read well on black, so the lettering simply follows the figure, as gold lettering always went with a gold figure.
A trophy without `figure_color` is the file it always was (no new key, the old palette).

The figure is not made again: a piece is a re-make of the trophy on the page from its closed figure (`source.stl`), only the
palette of its twin differs. The colour is the piece's own: a piece without one never inherits the colour of the trophy on
the page.

**The farm's spools.** A colour is on offer when a plain (not dual) spool within 12 ΔE (CIE76, `Palette::distance`) of it is
loaded, with at least `OrderService::MIN_SPOOL_G` on it, in an enabled machine that is online and changes spools by itself
(`TrophyColors::spool`; the nearest, a silk before another finish as near). `GET api/trophy/fit` returns
`colors: {gold|silver|bronze: {hex, available, spool}}` with every check, the page starts with the same from the server.

**No such spool.** `series/piece` does not give the colour: the piece is made in the colours a trophy always had, its
`trophy_piece.color_missing` names what was asked and the answer says `color: null, color_missing: "silver"`. The page says
so before anything is made: the row shows the colour crossed out with "teď není" and the box says "Barvu stříbrná teď na
farmě nemáme: tyto kusy vyjdou ve výchozích barvách trofeje". The placing is lettered all the same.

**The order.** `TrophySeries::orders` → `TrophyColors::pick`: the parts of the painted twin that carry the colour (figure,
lettering) get the colour's spool, every other part (the base) the spool of **that machine** nearest to its own colour;
the first part's colour is the order's first colour, the others go as `partColorIds` (`OrderService::create` then finds the
machine that holds them all). The customer may change them on the order page. A piece without a colour, or whose spool is
gone since it was made, is ordered as a series piece always was (no colour chosen, by parts off).

### 18.4 The page

Under the lines of the series a box appears once a line carries a placing or a colour: the switch "Barvy podle umístění",
"Kam napsat umístění" (Vpředu (nad jménem) first and chosen, then the other sides of the chosen base) with a note of what the
choice means, the colours the farm lacks, and a legend of the colours in use ("zlatá × 2"). A dot of the legend shows the
model on the stage in that colour (the colour runs of the painted twin, every run but the base's recoloured in the browser:
no piece is made for it) and a note over the stage says where its placing will be ("Barva zlatá: „1. místo“ bude vpředu nad
jménem. Model zatím ukazuje jen barvu…"); the same dot again returns the model's own colours. The placing itself is not drawn
on the stage: that would be a re-make of the trophy per colour. The list under the lines shows every piece with its placing,
where it goes ("1. místo (vpředu)") and a dot of its colour; the hint of the three fields says the placing is written in front.

One typed line with a placing or a colour is the trophy itself: before it goes to the order it is made again with the
placing in front (`options()` sends `place`, empty when there is none) or on the chosen side (`sides`) and the figure in the
colour (`figure_color`).

API: `series/piece` takes `place`, `place_side` (front, back, left, right; front unless said), `color`, `series_placed`; `make`
and `{file}/base` take `place`, `figure_color` and `series_placed` (null takes them away, nothing said keeps them); `fit` takes
`place_side`. With a row of three lines in front the box says "Celá série bude mít podstavec 44 mm (vpředu tři řádky)…".

### 18.5 Tests

`tests/Feature/TrophySeriesPlacesTest.php`: the rows (old ones unchanged), teams and groups, the fit of a placing by its
side, the placing on the chosen side and the fallback to the common side, the refusal of a side that does not fit, pieces in
three colours from one figure and their orders with the farm's spools, the missing spool, a trophy made in a colour, the page.
`tests/Feature/TrophyPlaceFrontTest.php` (6 Dec): the front as the default (three lines, the placing the biggest, the letters
frontmost, the back untouched), a placing with a name and no second line, the low base that grows for the third line, the
front refused by the plan and by the engine, back / left / right as before, one trophy remade with and without its placing,
the order of front-placed pieces with their spools, a figure from a photo, the page. Added the same day: every piece of a
series with three lines in front on one taller base (three lines, two, none, nothing said) and the trophy on the page with
it, the price higher than on 30 mm and the order's price as the page's, back to 30 mm without it; a column series with a back;
a long left line that keeps its width-held size; the least heights equal in PHP and Python, `clean()`.

### 18.6 Not done / open

* The 3D preview of a colour does not show the placing: only a made piece carries it (one typed line is made before the
  order; a series is made piece by piece at the order, as before). The note over the stage says where it will be.
* An animal's base takes no placing in front (its plaque is the pet engine's own): the placing only colours it.
* A piece without a colour is still ordered with no colour chosen (as every series order was); only coloured pieces come
  with their spools.
* Unverified by a print: silk silver and copper lettering on the black base.
* The plate and the hexagon: their face, not the height, narrows the name of three lines (4 mm capitals for "Jan Novák" on a
  120 mm figure, as on two lines). A wider plate for a series with placings would be the owner's call (the base grows under
  the figure).
* A 44 mm base (54 mm column) under a 120 mm figure is not yet seen printed.

## 19. A series is ONE order; fixed series prices; one trophy in gold, silver or bronze (6 Dec 2026, `feature/trophy-series-order`)

The owner, 6 Dec 2026: a series is ordered and paid at once with one shipping, "jak mapy"; each piece printed with its own colours;
the admin sees one order with its parts and a part can be reprinted alone. Fixed prices per piece by size, editable in admin. A
single trophy may be ordered straight in gold / silver / bronze. Printers: as before (changer machines incl. the Kobra X; only maps
are INDX-only).

### 19.1 One order, its pieces child orders

The mechanism of the giant statue and the map of tiles (docs/W.md §12, `GiantPrints`): parent + child orders (`kind = piece`,
`parent_id`, `piece`). New column `farm_orders.series` (json, migration `2026_12_06_200000_farm_orders_trophy_series`):

* **Parent** (`FarmOrder::isSeries()`: `kind = print`, `series` set): `series = {token, pieces: [{file, copies, name, dedication,
  place, color}]}`, one row per distinct line (`file` = the piece's coloured twin, the file that prints). Its `model_file_id` is the
  first piece's twin (the order page shows it), `copies = 1`, never sliced itself (`OrderService::create` makes it
  `awaiting_choices` whatever `slice_on_demand` says, `quoting()` is true for it whatever `quote_before_slice` says). The
  estimate (minutes, grams: the parcel's weight) is the first piece's × the number of pieces (`estimateInto`).
  `TrophySeries::order()` makes it (`POST api/trophy/series/order` → `{order, orders: [order], quote}`); the same token ordered again
  while unpaid gives the same order back. The daily limit counts it once.
* **Payment** (`OrderFlow::pay`): one payment, one delivery, the price of §19.2. The slot the page sends only names the colour shown;
  no spool is checked for the parent (the pieces have theirs). Then `TrophySeriesPrints::start()` makes the children and the parent goes
  `queued` (or waits `paid` for the operator when the farm asks for approvals or the delivery is to be agreed; a series is not held
  for approval like a giant statue).
* **Pieces** (`FarmOrder::isSeriesPiece()`: `kind = piece`, `series` = its own row + token): one per line, `copies` = the pieces with
  that line, `number` = parent's + `-01`…, no customer, no price, no mails. Each is the whole painted file (figure, base, lettering),
  printed **by parts on one plate of one machine that changes spools**: `TrophyColors::plan()` – with a colour, the machine of that
  colour's spool (`spool()`) and the parts as `pick()` gives them (figure and lettering gold/silver/copper, base the black of that
  machine); without one (or its spool gone since), the trophy's own colours (smooth: white figure, gold name; faceted: gold), every
  part from the spool of the machine nearest to its colour, the machine whose spools come nearest. `OrderService::spoolsForParts`
  makes the plates. No such machine at all: the piece takes the parent's spool in one colour.
* **Slicing and printing**: the pieces are sliced one after another (`GiantPrints::sliceNext`, the slow queue), each by
  `PrepareFarmOrder::prepareOnePlate` like any painted order; once sliced a piece is `queued` (no payment of its own). A piece waits in
  **its own machine's queue** (`Dispatcher::queue`: pieces with `series` whose parent is `queued`/`printing`; the parent itself is
  never in a queue) – not taken by any machine of a class as a part of a statue is (`GiantPrints::take` skips them). The parent goes
  `printing` with its first piece, `done` with its last (money captured then), `GiantPrints::pieceMoved`/`count`; cancelling the
  parent cancels the pieces and gives the money back (by the printed share when pieces already ran), `parentMoved`.
* **Reprint alone**: a piece the printer stops waits `stopped` as any paid print; the operator prints it again from its own admin page
  or from the series' table ("vytisknout znovu", `OrderFlow::reprint`); a failed slice "nařezat znovu" (`GiantPrints::again`, same
  machine). The parent goes on meanwhile.
* **Pages**: the order page (`farm/_trophy_series.blade.php`, state `series`) lists the pieces with line, colour and copies, the
  price per piece and, once paid, "Vytištěno x z n" and the state of each; the material/colour/settings form is not shown (nothing to
  choose). The admin order page (`admin/farm/_trophy_series.blade.php`) shows the pieces (before the payment the rows), each child
  order linked with its colours, machine, state and the reprint/re-slice buttons; a piece's page says "Kus n z N série trofejí".
  The operator's mails name a piece by its line (`line_series_piece`).

### 19.2 Fixed series prices per piece

`App\Domain\Farm\TrophySeriesPrice`, setting `trophy_series_prices` = pairs [up to mm of the **figure's height** (as
`StatuePrice::trophyFigure` measures a trophy: the taller base of a placing in front does not change the band), Kč with VAT per piece].
Defaults (placeholders, the owner sets them): `[[80, 250], [120, 350], [160, 490], [210, 690]]`, same 2 % tolerance as the statues.
A figure from a photo made without the trophy page (no figure height of its own) is measured by its longest side, as the statue
prices measure it.
Edited in the farm's settings right under `statue_prices` (same pairs rule; `[]` = no band; a form without the box keeps them).

* 2+ pieces: pieces × the band's price (`OrderService::withSeriesPrice`, the `statue` key of the price like a statue / charm, so the
  share of a cancelled running series works; `price.series = {pieces, unit, total, size_mm, band_mm}`). The computed-vs-fixed
  comparison and the discount are gone.
* A figure over the last band (or no bands): no price → `quote.inquiry`, `series/order` 422 `series_inquiry`, the inquiry form and the
  operator's mail (now with the figure's height) as before.
* One piece keeps `statue_prices` (490/690/990/1490). **Superseded 8 Dec 2026 (`feature/price-clarity`, Roman):** one trophy costs
  the same band as one piece of a series (`StatuePrice::forOrder` takes `trophy_series_prices` for a file with a figure height,
  `trophyFigure`), so n pieces cost n × one trophy. Exact within the bands since 9 Dec 2026 like every statue price (OrderService::withStatuePrice; F26-000253 computed 443 Kč for a 350 Kč trophy); only above the last band is it a floor. A figure
  taller than the last band, or no bands at all: the statue tiers of its size as before. The default figure of 120 mm → 350 Kč.
* The page shows "Cena za n kusů: X za kus podle výšky figury." and the total (`GET api/trophy/{file}/quote` →
  `{count, total, unit, size_mm, band_mm, inquiry}`).

### 19.3 One trophy in gold, silver or bronze

Under the price, for one piece: "Barva trofeje" – Zlatá / Stříbrná / Bronzová / Jiná barva (vyberete v objednávce), "Jiná barva"
ticked until the visitor picks one. A colour makes the model again with `figure_color` (the stage shows it), and "Objednat" posts
`POST api/trophy/order {file, color}`: the order of the coloured twin with its spools chosen by `TrophyColors::pick` (figure and
lettering from the colour's spool, base the black of that machine), so the order page opens with the colours set and the customer only
pays; the answer is `{url, color, color_missing}`. A colour the farm has no spool for (`TrophyColors::offer`) is greyed "teď není" on the
page with "Barvu … teď na farmě nemáme. Barvu vyberete na stránce objednávky."; asked anyway, the order is made without colours
(`color_missing`) and the order page offers its palette. "Jiná barva" goes the way it always went (`?open=` the home page). A colour word
or placing in the one typed line wins over the tile.

### 19.4 Tests

`tests/Feature/TrophySeriesOrderTest.php`: a series of five lines (gold ×2 by placing, silver, bronze, one without colour ×2) → one
order of 6 × 350 Kč, the order page with the pieces and one colour, paid once → five child orders on the changer machine with the
colours of their placing and the black base (the one without a placing in the trophy's own colours), the first sliced for real on one
plate and in its machine's queue (the parent never), not taken by `GiantPrints::take`, stopped → reprinted alone from the admin, all
printed → the parent done; a paid series under approval keeps its pieces out of the queues until approved, a cancel takes the pieces
and gives the money back; the admin edits the bands (right under the statue prices, bad lists refused, an older form keeps them, `[]`);
a figure over the bands → inquiry, nothing ordered, a band that reaches it → ordered; one trophy in silver → order with silver figure and
lettering and black base at the statue price, without the silver spool → `color_missing` and no colours chosen; the page in three
languages. Updated: `TrophyTest` (3 pieces = 3 × band, one order; inquiry by no band; three names = one order), `TrophySeriesPlacesTest`,
`TrophyPlaceFrontTest` (the taller base does not change the price; pieces of the paid series with their spools).

### 19.5 Not done / open

* Not printed: a series piece is a painted one-plate order like a single coloured trophy; the prime-tower room of §5 applies to each.
* The parent's estimate of minutes and grams is the first piece's × the count until the pieces are sliced (then their sums).
* A piece's colours are chosen at the payment from the spools loaded then; the page showed the colours of the moment it was made.
* `trophy.price.discount` and the old `trophy.order.note` texts are no longer used.

### 19.6 The stage shows what is made: the first piece of a series; the colour under the price for pieces without one (6 Dec 2026, `fix/trophy-series-preview`)

The owner, 6 Dec 2026: a trophy with "2. místo" in silver, then lines added to "Série se jmény": the lettering on the base turned to
"1. místo" while the colour stayed silver. The cause was on the page: the stage was made again only when the series came to need the
taller base (`syncPlaced`); that remake took the placing of the first line but kept the name of the front fields, and the colour came from
the single-trophy rules (`soleColor`: the first line's colour when the farm had its spool, else the colour under the price – so a "1. místo"
whose gold was not loaded fell back to the silver chosen for the single trophy). With two or more lines nothing remade the stage at all.
The server was not at fault: `figure_color: null` on `{file}/base` takes the colour away (a test says so).

The rule now (`trophy.ts`):

* **Nothing typed in the series box**: the stage is the front fields (name, second line) in the colour chosen under the price, as before.
* **Lines typed** (one or more): the stage is the **first line's piece exactly as `series/piece` makes it** – its name and second line (a
  line without a name of its own takes the front's, as the server does), its placing in front or on the chosen side, its colour, the series'
  base height. One line is the trophy itself (it was always ordered with the line's text; the front fields are no longer overwritten). A note
  in the series box says it: "Náhled ukazuje 1. kus série: Jan Novák · kapitán · 1. místo · zlatá" (one line: "…trofej podle řádku série…"),
  and one under the front fields: "V sérii jsou napsané řádky: model ukazuje 1. kus série. Tato pole platí, až řádky série smažete."
* **The colour of a piece** (`pieceColor`): its own (the word at the end of its line, or its placing 1.–3. with "Barvy podle umístění" on)
  when the farm has that spool; an own colour the farm lacks gives the trophy's usual colours (as `color_missing` always did); a piece
  **without a colour of its own takes the colour chosen under the price**. So a silver trophy with plain lines added stays silver on every
  piece without a placing, and the series box says "Kusy bez vlastní barvy: stříbrná (barva vybraná u ceny)." The list of the lines shows
  every piece in the colour it will be made in, the legend counts them so.
* The picker under the price therefore stays for a series too, as "Barva kusů bez vlastní barvy" with "Výchozí barvy / podle stylu trofeje"
  in place of "Jiná barva" (a series has no colour form on its order page).
* **The order**: the page sends `color` with every piece, the tint for those without one, so `series/piece` marks `trophy_piece.color`, the
  parent's `series.pieces[].color` and `TrophyColors::plan()` of each child order are exactly the colours the list and the stage showed. One
  trophy is ordered (`POST api/trophy/order`) in the colour it stands on the stage in. No server change was needed.
* **Back to one**: deleting the lines brings the front fields and the colour under the price back on the stage (the tint is never reset).
* **When the stage is made again**: the page keeps what the file on the stage was made with (`madeLook`: name, second line, placing,
  colour, the series' base, the other sides) and makes it again 500 ms after any change makes that differ (`syncLook`): the front fields, the
  first line, the switch, the side of the placings, the colour under the price, the spools the farm has. Typing the second and later lines
  makes nothing again. Before an order the stage is made again if it is not yet what the page says.

Tests: `TrophySeriesOrderTest::test_the_stage_is_the_first_piece_and_the_pieces_without_a_colour_take_the_one_under_the_price` (a silver
single trophy, nothing said keeps silver, null takes it away; the stage made as the first line, its piece with the same lines, placing,
colour, base and palette; two plain pieces silver as sent; one order gold/silver/silver, paid: child orders with the silver spool and the
black base) and `test_the_trophy_starts_smooth_and_the_page_says_what_the_stage_shows` (smooth default in `clean()` and on the page in three
languages, the new notes and texts).

## 20. A tournament: gold, silver, bronze for the winners, identical pieces for the participants (6 Dec 2026, `fix/trophy-series-preview`)

6. 12. 2026 Roman: turnaj – medailové dlaždice + počet účastnických kusů. A tournament organiser wants many identical trophies for every
participant and one to three special ones for the winners; all one size and base, one order.

**Step 1 "Nápis" of the panel** (`#trophy-set`, right under the window that asks for the lettering):

* **Trofeje pro vítěze**: three tiles Zlatá / Stříbrná / Bronzová (`data-medal`, toggle buttons). Gold is on from the start: one trophy is
  the gold one, made gold at once (`figure_color: gold`). Under each tile that is on, its own two lines: gold's are the front fields of
  always (`trophy-name`, `trophy-ded`), silver's and bronze's `trophy-name-silver` … `trophy-ded-bronze`. The last piece of the set cannot be
  switched off ("Aspoň jeden kus musí zůstat").
* **Počet dalších kusů (pro účastníky)** (`trophy-count`, 0 from the start, its meaning until now – identical pieces with the front's lines –
  is gone): that many identical pieces with their own common two lines ("Turnaj Plzeň 2027" / "účastník") and a colour picked right there
  from the farm's colours (`trophy_crowd_color`).
* **The participants' colours** (`TrophyColors::others()`): gold, silver, bronze when loaded, then every other plain spool a trophy can print
  from now (a changer machine, online, enough on it), one per colour; **never a colour within 12 ΔE of the base's black** (it would vanish
  into the base). **The default is white** (`PARTICIPANT_DEFAULT_HEX` #f4f4f2, the farm's silk/PLA white) when loaded, else the first colour
  that is not a medal's, else the first. A colour that is not gold/silver/bronze travels as its hex (`#rrggbb`): `TrophyColors::known()`,
  `hex()`, `label()` (the farm colour's name, "bílá") and the rule `TrophyColors::rule()` of `make`, `{file}/base`, `series/piece`, `order`
  take it; `spool()`, `pick()`, `plan()` find its spool like a medal's. Nothing loaded: no colour, the pieces come in the trophy's usual colours.
* **The back and side lettering** (the existing sides, §17) is common to every piece, winners and participants; said under the fields.
* The window that asks for the lettering after a figure is chosen says its two lines are the gold trophy's and takes the participants'
  count at once (`trophy-ask-count`); silver, bronze and the participants' lines and colour are set right after in step 1.

**The switch over the stage** (`#trophy-view`, top left over the viewer): Náhled: Zlatá / Stříbrná / Bronzová / Účastník – only the kinds the
set has, when it has two or more. The stage is that piece exactly as it will be made (its lines, its colour, the set's base): the switch,
typing a kind's lines or count, or switching a tile on shows that kind (`view`, `lead()`, `syncLook()` of §19.6 makes it again).

**All pieces the same size and base**; the taller base of a placing over two lines (§18.2) does not arise (the set has no placings).

**Price**: one rule, the existing one: **one piece** = the fixed statue price of its size (690 Kč at 120 mm); **two or more pieces**
(winners and participants counted together) = pieces × the band of `TrophySeriesPrice` (350 Kč at 120 mm), shown at once with the price
per piece ("Cena za 12 kusů: 350 Kč za kus"). The old computed-price-with-discount is not used (§19.2).

**Order**: the series order of §19: the pieces of the set are its lines (`rows()` → `groups()`): one line per kind, the participants one line
with `copies` = their count. `series/piece` gets `own_lines: true` (an empty line is no line, never the lines of the trophy on the stage) and
the kind's colour; ONE order (`POST api/trophy/series/order`), paid once; after the payment **one child order per kind** – gold ×1, silver
×1, participants ×10 copies – each printed by parts with its colour's spool and the black base (`TrophyColors::plan`). Identical pieces are
one child of N copies, not N children (the mechanism of §19: one row per distinct line). One piece only (gold alone) goes the single way
(`POST api/trophy/order {color}`).

**Série se jmény** stays as the advanced way (a name per piece, placings, colour words): lines typed there **replace** the set – the tiles
and the participants' fields wait (disabled), the stage is the first line's piece (§19.6) and the series box says so ("Řádky tady nahradí
trofeje pro vítěze i účastníky…"). The participants' colour stays and is the colour of the lines without one of their own ("Barva řádků bez
vlastní barvy"). The colour picker under the price (§19.3, round 1 of this branch) is gone: the medal tiles and the participants' colour
took its place.

Not done / open: a bigger trophy for the winners (the owner: later); the homepage router has no trophy entry form of its own (it links the
page), so the set lives on the page only. A large participants' set reserves much filament: with 800 g on a spool the reservation of ten
120 mm pieces can leave a part to the nearest other spool (the base silver instead of black) – the farm needs full spools for big sets.

Tests (`TrophySeriesOrderTest`): `test_a_tournament_of_one_gold_one_silver_and_ten_participants_is_one_order_of_twelve` (fit with the
participants' colours, white the default; 1 piece 690, 12 pieces 12 × 350; the stage switched to the participant = its piece, same lines,
colour, palette; an empty piece has no lines; one order gold/silver/white with copies 1/1/10, its page and the admin naming "bílá"; paid:
three child orders, each with its colour's spool and the black base), `test_the_colours_of_a_tournament_are_the_medals_and_the_farms_spools_but_never_black`,
`test_the_page_starts_with_the_gold_trophy_and_offers_silver_bronze_and_the_participants` (cs/en/es).


## 21. Lettering half sunk; the ends of a wrapped line in their colour (6 Dec 2026, `fix/trophy-letters-sunk`)

6. 12. 2026 Roman: nápisy zapuštěné do poloviny. On the round plinth with "1." / "místo" on the front and "FC vejprnice" / "2027" on
the back he asked "bude tu problém s barvami? a vystouplé nápisy zapustit na polovinu proti dnešku".

* **The colours.** The ends of a long wrapped line came out partly black (the "F" of "FC") with a black strip across the last letters
  and a gold strip of the wall beside them, in the viewer and so in the print (the viewer shows the same per-triangle parts). Cause:
  the warp lays a letter's x out along the arc at the wall's radius (`angle = x / R`), `face_parts` unrolled the arc at the radius of
  the letters' inner face (`R - 0.4`), so the outline drifted towards the middle of the line by `x * 0.4 / R` (0.4 mm at 30 mm from
  the middle, against an outline grown by 0.1 mm). It hit every wrapped line, the front's too, worst at the ends of a long line:
  the round plinth, the back of the plate and the column's shaft. `bent_name_outline` now notes the radius the arc was laid out at
  (`arc_r`) and where the wall is (`wall`); `face_parts` unrolls at `arc_r`, and a triangle at the wall that faces out of it is the
  wall (inside a letter's outline the wall is gone: such a triangle is only a crumb within the outline's 0.1 mm). On the screenshot
  case 2154 triangles of the letters were black and 768 of the wall gold; now none either way, on every base.
* **Half sunk.** A letter keeps its thickness but only half of it stands out of its face (`mesh_tool.TROPHY_LETTER_OUT` = 0.5); the
  other half sits in the base, with the small overlap that keeps the union clean (0.2 mm flat, 0.4 mm wrapped). Front, back, left and
  right, on every trophy base: the round plinth, the plate, the hexagon and the column 0.6 mm out (of 1.2), the square plinth and a
  plaque under a trophy 0.5 mm out (of 1). The plate of `round_plate` still stands `ROUND_PLATE_PROUD` (1.8 mm) out of the cylinder.
  A statue's plaque without a trophy and a pet's base are not changed (same file byte for byte). The colour boundary is at the wall's
  surface: the letter's sides from the wall out are gold, the wall black; what of a letter lies inside the base has no faces.
  No size, price or fit check depends on how far the letters stand out (they never counted in `plinth_mm` or `face_width_mm`).
* Test: `tests/Feature/TrophyLettersSunkTest.php` (the round plinth, the column and the square plinth of the screenshot's lines: every
  triangle standing out of the wall is gold, no outward triangle of the wall is, front and back stand 0.6 / 0.5 mm out).

## 22. Round 3 of the figures: five more a sport, and nohejbal (7 Dec 2026, `feature/trophy-figures-3`)

7. 12. 2026 Roman: "Nech vygenerovat dalších 5 kvalitních trofejí pro každý sport, přidej nohejbal." The paid generation was his.

### 22.1 What was made

* **Five new figures for each of the 24 sports**: `<key>_6` … `<key>_10` (table tennis, which had six, `_7` … `_11`). Every sport now
  has ten (table tennis eleven); `MAX_VARIANTS` (12) is untouched. 120 new figures plus the 5 of nohejbal: **125**, the gallery has 246.
* **The words** (`trophy_variants.CONCEPTS`, the block "round 3") were written after the contact sheets of the five a sport there were,
  so that the new five differ from them: other moments of the game, men and women, a child (about ten years old) in most sports,
  an older player where it fits (the coach, the moustached old-timer, the golfer lifting his flat cap, the marathon runner with a
  beard, the snooker player), two wheelchair athletes (basketball, table tennis), a beach volleyball pair, a biathlete, a ski jumper
  landing in telemark, a race walker, a cyclocross girl on a small bicycle, a time-trial rider. The objects got shapes of their own:
  a loving cup with three handles, a cup with a laurel band, an amphora, a cup with a 1, a torch cup; a star on a globe, a faceted
  star on an octagonal column, a fist holding a star, a star with a 1 in a ring, a star on a 1-2-3 podium; three medals in a fan, an
  order (Maltese cross with a crown), a winged medal, a sunburst medal with a cup, a lion medal; a ball in a cup, a ball on a comet
  trail, a ball before a goal, the number-10 jersey on a ball, a ball on a crest; a pawn, king and queen together, a knight before a
  board, a girl holding a king, a faceted modern king; a leaping trout; a dart standing on its point, a dartboard in a star; a pin
  with a laurel and a star, a ball on three pins; the eight ball in laurel and on a star.
* **Bowling balls are smooth** in the words ("without finger holes", §16): none of the new figures has finger holes.

### 22.2 Nohejbal, a sport of its own

* `TrophyGallery::KEYS` has `nohejbal` after `volleyball` (25 sports). Its figures: `nohejbal` (the smash, the scissor kick, the sole
  of the foot on the ball above the head), `nohejbal_2` (a header, the ball on the forehead), `nohejbal_3` (receiving with the inside
  of the foot), `nohejbal_4` (juggling the ball on the thigh), `nohejbal_5` (a woman volleying the ball on the instep). Every ball
  touches the foot, the head or the thigh and is part of the one body; the hands never touch it; no net. The words share `NOHEJ`
  (feet and head only, T-shirt, shorts, indoor shoes without studs, no net, no ground).
* `nohejbal` was made like the other first figures of the picture route: `CONCEPTS["nohejbal_1"]`, built with
  `build nohejbal --raw v_nohejbal_1.glb`. `trophy_gallery.PROMPTS` has a `nohejbal` entry only so that the scripts walk the sports in
  the order of the tiles (`files()`, `check`, `sheet`); its words were never sent.
* Labels `trophy.figure.nohejbal`: cs "Nohejbal", en "Footvolley (nohejbal)", es "Futvóley (nohejbal)" (`lang/src/trophy.json`,
  merged by `scripts/lang_add.py`). The search over the tiles matches the label and the key, so "nohejbal" finds it in every language.
  Nothing else in the app lists the sports (the generator's words, the description and the photo do not choose a sport).

### 22.3 How, and what was thrown away

* The route of §11/§13 unchanged: a Gemini picture, looked at, then Tripo image-to-model (40 credits), `build` (one closed body,
  flat bottom, 60 000 triangles, 100 mm, the thin parts alone sleeved to 2.5 mm at 80 mm).
* **Concepts drawn again: 20 of the 125 (149 pictures in all).** 16 before any credit was spent: a two-handled cup for the
  three-handled one; an open slot in the star's column; a barrel for a hockey winner's cup; a woman goalkeeper whose jersey showed a
  bare torso; a golfer repeating an existing swing; putters drawn as plain rods or a bat (`golf_9`, `minigolf_9`, `minigolf_10`); a
  basketball pose too close to `basketball_4`; a lay-up on the toes of one foot; a beach volleyball player with a bare midriff on a
  sand plate; a runner with a bare midriff; a cyclocross bicycle with an open ring for a wheel, then one too close to `cyclist_5`
  (it became a girl on a small bicycle); a catfish with long free whiskers, twice (it became a trout); nohejbal: a ball on the shin
  instead of the thigh, a woman in the air with no foot on the ground. Five more after their model was seen (below).
* **Models made again (7 Tripo tasks after the first 125)**: `cup_8` and `cup_9` (ragged blobs on the rim of the open bowl; the
  first retry of the same picture was no better and one task failed; the words then closed the urn's mouth with a disc and filled
  the bowl, and both came out clean); `runner_8` (a lumpy wreath held over the head and a rough face: now the wreath is worn as a
  crown); `swimmer_8` (the face hidden by the hands at the goggles, a bodybuilder: now a lean swimmer stretching an arm); `pool_9`
  (a short cue like a bat: now a long cue held diagonally across the chest).
* **Loose parts joined** (`join`): the stick of `floorball_6`, the balls of `floorball_8`, `floorball_10`, `bowling_6` and of the
  smash `nohejbal`; the build would have dropped them.
* **A shallower bottom cut** (`build --cut 0.006` instead of 0.02) for `hockey_9` (its stick lies flat on the ground: the 2 % cut
  sliced it to 2.1 mm and a sleeve cannot grow below the bed) and the two swimmers rising out of a wave (`swimmer_6`, `swimmer_9`:
  the thin edges of the wave on the ground, 1.5 and 2.0 mm). Now 3.1, 3.0 and 4.0 mm, the look unchanged.
* **Tripo**: 132 image-to-model tasks in `variants.jsonl` (125 + 7) = 5 280 credits by the log. The account went from 7 045 (+ 25 000
  topped up by the owner during the run) to 26 685, i.e. 5 360: 80 more than the log (the key is shared with the site's generator
  on this PC, and one task failed). Gemini: 149 concept pictures.
* `trophy_variants.models` now keeps at most `--batch` tasks running and starts the next when one ends (the generator refuses more
  than about ten at once with HTTP 429: the old batches died on it); `fetch <name>` downloads a task already logged; the raw GLB is
  written to `.part` and renamed, so a build never reads half a file. The build must run with the Python of `PYTHON_BIN` (the other
  one on this PC lacks `shapely`).

### 22.4 Checks and tests

* `stand` over all 246 files and every new figure looked at on its tile; the doubtful ones also from the front, the side, behind and
  above. Contact sheets: `C:\tmp\trophy_figures3\` (one PNG a sport with all its figures in a row, and `overview.png`).
* `tests/Feature/TrophyTest.php`: `test_round_three_gives_every_sport_ten_figures_and_adds_nohejbal` (nohejbal after volleyball, 25
  sports, its five figures, its label in three languages and its tile on the page between volleyball and handball; every other sport
  ten figures or more with its round-3 numbers); the existing tests cover every file (closed, one body, z = 0, 100 mm, 20 000 to
  150 000 triangles, a 300 px picture) and now run over 246 figures.

### 22.5 Open

* None was printed. The thinnest free parts are what §11.5 says for the earlier rounds: sticks, clubs, cues, ski poles, the biathlon
  rifle, the darts in raised hands, the arms spread wide (`football_8`, `swimmer_10`, the skiers, nohejbal); all pass 2.5 mm at 80 mm.
* `cup_9` and the medals of §13 repeat their front mirrored on the back (the generator guesses the back from the front).
* Figures on one foot whose centre of mass lies outside the foot (`stand`): `nohejbal_3` (5.8 mm), `nohejbal_4` (10.3 mm),
  `nohejbal_5` (4.5 mm), `basketball_10` (4.7 mm), `runner_7` (3.6 mm), `football_10` (3.1 mm). Like `runner` and `runner_4` (§11.5)
  they stand because the plinth is fused to them (§10); the ankle carries the figure. Every other new figure has its centre of mass
  over its feet. `stand` prints BAD only for `cup_3`, `golf` and `chess_3` of the earlier rounds (the unsteady measure of §13).
## 23. Short filament: the piece waits for the operator, never another colour (7 Dec 2026, `fix/trophy-filament-wait`)

Roman, 7 Dec 2026: "Upozornit, obsluha musí doplnit filament." A trophy set (series, tournament) never prints a part in another colour
because the farm's spool is short or missing; the piece waits, visibly, until the operator refills it. The customer is not blocked:
the payment is as in §19, everything here is on the farm's side.

### 22.1 Where the colour was switched until now

* `TrophySeriesPrints::spools()` → `TrophyColors::plan()`: with the colour's spool gone (no spool within 12 ΔE with at least
  `MIN_SPOOL_G`, or `pick()` failing) the piece fell back to the trophy's default colours on the "nearest" machine; without a colour
  every part took **the nearest spool of a machine whatever its colour** (a white figure became silver, a black base dark grey).
* `TrophyColors::pick()`: the base took the machine's nearest spool to black whatever it was.
* `OrderService::spoolsForParts()`: a part whose colour is not among `secondSpools()` of the machine (a spool under 50 g, another
  family of plastic) printed **from the first colour's spool** (`$slot ??= $main`).
* No plan at all: the piece took the series' own spool in one colour.
* Nothing checked the grams a piece needs against the spool before a machine started it.

### 22.2 What it does now

* **Strict spools** (`App\Domain\Farm\TrophyFilament::plan`, used by `TrophySeriesPrints::start`): every part of a piece (figure,
  base, lettering) takes a spool of the colour the piece was made in (within `TrophyColors::MAX_DISTANCE`), on one enabled machine that
  changes spools by itself; the machine holding most of the colours wins (online first, fuller spools). The plates are built here,
  not by `spoolsForParts`, so no part falls back to the first colour. `TrophyColors::pick` (one trophy, §19.3) returns null when the
  machine lacks the base's black: the order page offers the colours instead of a wrong base.
* **Waiting** is kept on the piece (`series.wait = {missing: [{color, hex, need_g, have_g, missing_g, loaded, place}], since}`, the
  json column of §19; no migration, no new status):
  * a colour no machine with a changer holds → the piece stays `uploaded` and is not sliced (`GiantPrints::sliceNext` skips it; the
    other pieces go on);
  * once sliced, a spool with less on it than the slicer's grams of that filament + 5 g (less what open orders reserve and what the
    queued pieces of series ahead of it on that machine take) → the piece is `queued` but `Dispatcher::kick` does not start it
    (`TrophyFilament::waits`, asked for every queued order; any other order never waits here).
* **The message** (Czech, the operator's words): "Doplňte filament: stříbrná PLA (Kobra S1 · ACE 3), chybí ~180 g; bronzová PLA, není
  nabitá v žádné tiskárně s měničem". On the series' admin page (red box with "Filament doplněn", each piece's row "čeká na
  filament: …"), on the piece's admin page, and on the admin overview "Tiskárny a fronta" (a box per series with the button). One mail to
  the operator when a piece starts to wait (`alertAdmin`, always sent). Grams of several pieces from one spool are summed in the box.
* **Going on**: `TrophyFilament::recheck()` runs when the spools are saved in the admin (`printers/load`, also the printer's detail:
  the flash says how many pieces go on), on "Filament doplněn" (`POST admin/farm/orders/{order}/filament`, says what still lacks), and
  every minute in `farm:watch`; a kick of a machine looks again too. A piece that waited for its slice is planned anew on the spools
  there now and its slice starts; a queued one is started by its machine like any order.

### 22.3 Not done / open

* Before the slice only the presence of each colour is checked; the grams are known (and checked) once the slicer names them per
  filament. A slicer result without grams per filament checks nothing.
* A queued piece waits for the spools of its own machine; a colour refilled on another machine does not move it there (re-slice by
  hand, "nařezat znovu").
* The customer's page shows such a piece as "čeká", without the reason.

### 22.4 Tests

`tests/Feature/TrophyFilamentWaitTest.php`: a series gold / silver ×2 / bronze, after the order the copper is taken off and the silver
is down to 3 g; paid as ever; the bronze piece waits before its slice with "bronzová PLA, není nabitá…" and no part of it on gold or
silver, the base black; the silver piece keeps its silver spool, sliced it waits with "stříbrná PLA … chybí ~N g", the machine starts
the gold piece and not the silver one; the messages on the series, the piece and the overview; "Filament doplněn" says what still
lacks; the spools saved in the admin (silver 1 kg, copper back) → both pieces go on (the bronze one sliced, the silver one started).
## 24. The supports of a trophy stand on its base, none on the base's walls (7 Dec 2026, `fix/trophy-supports-on-base`)

F26-000246 (order 664, the cyclist on a square base, silk "duhová Forest" and black, Kobra X #12, 6 Dec 2026): the tree supports
under the rider and the bicycle grew from the bed round the base, up to 140 mm, and left spaghetti where their tips met the figure
(under the arms, the helmet, the edges of the rider); small black supports stuck to the front face of the base.

### 23.1 Why

* `PrepareFarmOrder::sliceSetup` gave `support_on_build_plate_only = 0` and the figures' angle (`farm.support_threshold_angle_figure`,
  32) to `origin = generated` alone. The trophy is `tool/trophy`, its coloured twin (what prints) `paint`: both got the printer's
  own settings (25° on the farm; whatever the printer row says about the bed).
* Even allowed to stand on the model (the shared process profile says `support_on_build_plate_only = 0` too, so the control slice
  below had it before as well), Orca 2.5's trees (`tree(auto)`, organic) go round the figure to the bed: the plinth is 36 mm deep
  under a figure whose arms and head reach beyond it, and a branch reaches the bed sooner than the base's top. The cap of the base
  overhangs its waist: Orca propped it on the front face (the "black supports under the letters").

### 23.2 What changed

* `ModelFile::standsOnOwnBase()`: generated, `tool/trophy`, and `paint` followed to its source (up to five hops). It replaces the
  `origin === 'generated'` test for `support_on_build_plate_only = 0` and the figures' angle (a printer's own setting still wins, the
  `+=` as before). `ModelFile::baseHeightMm()`: `tool_params.pedestal_h_mm`, else the generation's `description.pedestal_h_mm`.
* **Support blocker** (`App\Engines\Mesh\SupportBlocker::add`): the project the farm slices gets, for every placed object (every
  copy), an Orca `support_blocker` volume – 3MF components, the figure the `normal_part` (its painting and filament kept), the box a
  `<part subtype="support_blocker">` in `Metadata/model_settings.config`. The box goes from under the bed to 0.6 mm under the base's
  top and reaches beyond the whole model by the figure's height above the base (at least 15 mm): nothing of a figure on its own base
  lies under the base's top outside the base, so the box only takes away the supports of the base itself (its walls, the cap, the
  letters) and the bed beside it; every tree stands on the base's top. With a margin of 15 mm alone the trees went to the bed just
  beyond it (31.9 g, trunks still 140 mm): a branch leans ~45° and reaches as far as it is high.
* Where: the painted project (`PaintedColors::project`, one plate of several filaments: the trophies' usual order) and the project
  of copies; a single copy of a figure in one colour is now sliced as a one-item project too (centred where the slicer centres a
  mesh) so it can carry the box. Only when the supports are automatic (not off, not a test), the piece was not turned by the
  preparer, and the base's height is known; `farm.support_blocker` (`FARM_SUPPORT_BLOCKER`, on) switches it off. The timings say
  `support_blocker: true`.

### 23.3 Measured (Orca 2.5.0 CLI on this PC, the farm's own path)

`tests/Feature/TrophySupportsRealOrcaTest.php` (skipped unless `ORCA_LOCAL`): the cyclist trophy of `TrophyMaker` (120 mm figure,
square base 30.1 mm, "Jan Novák / Okresní přebor 2026" in front, gold on black silk), ordered gold on a Kobra X profile and sliced by
`PrepareFarmOrder` (one plate, two filaments, prime tower). Pictures and G-codes: `C:	mp	rophy_supports\{before,after}`
(`cyclist_supports.png` front/side/first layer, `front_face.png`), the scripts `analyse.py`, `letters.py`, `variant.py`.

| | before (main) | after |
| --- | --- | --- |
| supports | 30.4 g (interface 0.26 g) | 23.5 g (interface 0.54 g) |
| whole print | 151.8 g, 367 min | 145.1 g, 355 min |
| supports on the bed | 6.7 m of first-layer support, 8.7 g beside the base under its top | none |
| tallest branch | 140.6 mm from the bed | ~110 mm, from the base's top (30.1 → 140.6) |
| support tips (islands ending under the model) | 54 | 51 |
| supports on the front face of the base | 658 segments under the cap, z 26–30 mm | 0 (back face 0) |

Other settings tried on the same plate (Orca 2.5, without the blocker unless said): angle 25 → 32: 30.4 → 30.9 g; 40°: 40.1 g, 60 tips
(Orca's angle supports *more* the higher it is); `tree_hybrid` 31.6 g; branch angle 60°: 33.1 g, still from the bed.

### 23.4 Sturdier tips for silk (proposal only, nothing changed in the tuning rows)

The spaghetti sits where the tips meet the figure; the tips of `tree(auto)` are 0.8 mm (`tree_support_tip_diameter`), the branches
2 mm (`tree_support_branch_diameter_organic`), `tree_support_top_rate` 30 %. On the blocked plate:

| process overrides | supports | whole print | tips |
| --- | --- | --- | --- |
| as now | 23.5 g | 145.1 g, 5 h 41 min | 51 |
| tip 1.2, branch 3 | 28.2 g | 149.8 g, 5 h 45 min | 45 |
| **tip 1.5, branch 3, top rate 50 %** | 27.6 g | 149.1 g, 5 h 44 min | 38 |
| interface 3 top layers, spacing 0.3, top z 0.2 | 23.0 g | 144.5 g, 5 h 42 min | 49 |

Proposal for silk (a row of "Ladění" for the silk kinds, Roman's call): `tree_support_tip_diameter` 1.5, `tree_support_branch_diameter_organic`
and `tree_support_branch_diameter` 3, `tree_support_top_rate` 50 %: a quarter fewer and thicker tips for +4 g and +3 min; with it a
slower support (`support_speed` 80 instead of 150, not measured) so the thin start of a branch is not pulled into the air.

### 23.5 Tests

`tests/Feature/TrophySupportsOnBaseTest.php`: a trophy and its twin stand on their own base (an upload does not); the painted trophy
order is sliced with `support_on_build_plate_only = 0`, the angle ≥ 32 and a blocker in `plate.3mf` (components, the painting kept,
the box from under the bed to under the top); a trophy in one colour gets a one-copy project with the blocker; a plain upload keeps
the farm's settings (no key, 25°, no project); the blocker wraps every copy, as wide as the model and its margin, and a project of
components is left alone.

### 23.6 Open

* Not printed. The box is honoured by Orca 2.5 as measured; Orca 2.4 (the S1's production slicer) reads the same 3MF format, not
  sliced here.
* A figure turned by the preparer gets no box (the base would not be at the bottom); a project of parts on parts is left alone.
* The supports of a figure that are not trophies (a bust or a pet from a photo with its base) get the box too; not measured.
* 8 Dec 2026 (F26-000250): the silk rows of §23.4 became the Kobra X tuning (7 Dec) but a painted plate took the base's rows only;
  since `fix/silk-figure-supports` the plate takes every filament's rows (the one reaching highest wins) and silk supports stand
  two layers off on one top interface layer – docs/AL.md §10.14. Measured there: the 1.5 mm tips put an interface roof on every tip.

## 25. Combined supports: trees to the bed where they can, on the base only where they cannot (9 Dec 2026, `fix/combined-supports`)

F26-000253 (the all-silk volleyball trophy with the walls/feet fix of docs/AL.md §10.15): the ankles held, but the base's top still
showed oval footprints with gold crumbs where the tree feet had stood. Roman rejected supports from the bed only (they do not reach
everywhere) and asked for both: trees go to the bed wherever they can, and only what cannot reach the bed stands on the base's top.
The base's walls and cap stay free (the 6 Dec problem, §24).

**Change.** `SupportBlocker::add($project, $baseTop, $margin)`: the box now covers **the base only** – the X/Y extent of the mesh's
vertices under the base's top – plus `farm.support_blocker_margin_mm` (`FARM_SUPPORT_BLOCKER_MARGIN`, 3 mm). It still runs from under
the bed to 0.6 mm under the base's top. Before, it reached beyond the whole model by max(15 mm, the figure's height), so every tree
had to stand on the top. `support_on_build_plate_only` stays 0. With the bed free beside the base, Orca's organic trees take the bed
where a branch can lean there; the rest still lands on the top, with the gap and sparse interface of §AL 10.15.

**Measured** with the local Orca 2.5 CLI. V0 = prod today: blocker of §24, walls 4, solid 100, bottom gap 0.2, bottom spacing 1.
Files: `C:	mp250\compare\combined\` (README, `C3_combined.png`, `CYC_NEW_combined.png`).

| | volleyball V0 | volleyball, base + 3 mm | cyclist V0 | cyclist, base + 3 mm |
| --- | --- | --- | --- | --- |
| tree feet on the base's top | 4 feet, 828 mm², 778 mm of bottom interface | **2 feet (inner knees), 111 mm², 97 mm** | 7, 1 122 mm² | **159 mm²** |
| trees on the bed | none | 3 trunks, 3.7 m of first layer, tallest 134.8 mm | none | 4 trunks, tallest 140.6 mm |
| support at the base's walls/cap (≤ 1 mm, under its top) | 0 | **0** | 0 | **0** |
| overhangs V0 props that are left without | – | **0 mm²** | – | 33 mm² (≈ 3 %: spots at the frame/legs and at the head; partly the 1 mm tolerance of the method) |
| supports, total, time | 17.6 g, 160.4 g, 5 h 44 | 21.9 g, 164.7 g, 5 h 55 | 23.6 g, 192.8 g, 7 h 15 | 31.7 g, 200.7 g, 7 h 35 |

A 2 mm margin gives the same result (115 mm² on the top, 0 at the walls). Nothing printed.

**Open.** The trunks from the bed are tall again (135–141 mm). That is the shape of F26-000246's failure (§24): spaghetti at the
tips. Since then the tips are thicker (1.5 / 3 mm silk rows) and the gaps are larger. Only a print shows whether it holds.

## 26. The shoes back on top of the base: the cut bottom of the gallery given back, a thinner joint (13 Dec 2026, `fix/trophy-feet-cut`)

The owner, a football goalkeeper of 120 mm on the round base: "na trofeji se mi zdají nohy příliš zabořené do podstavce". The base
was not the cause: it reached 0.96 mm into the figure (§10). The gallery was. `trophy_gallery.build` cut the lowest 2 % of every
figure flat so that it stands (§11), and the generator's figures already stand on flat soles: the goalkeeper's raw model stands on
242 mm2 with 0.1 % cut and on 346 mm2 with 2 %. At 120 mm the cut took 2.4 mm and the joint 1 mm of a shoe that is 6-7 mm high.

* **The gallery** (`scripts/trophy_feet.py`, the head of the file is the manual): every figure of `resources/trophy` is kept as it
  is (sleeves, growing, joined balls, thinning) and gets back under it the slab of its raw model that the cut took, down to the
  lowest level at which it still stands on 60 % of the face it stood on (`SHARE`), 0.3 mm above the raw model's lowest point at
  the least (`LEAST`). The raw model is set under the figure by the best quarter turn and then by the scale and the shift that
  bring the two surfaces together (the closest 70 % of the points decide); the median distance after it is 0.07-0.14 mm, the
  grain of the measure. The figure is 100 mm high on z = 0 again, so it is 1.7 % smaller than it was.
* **Done to 234 of the 246 figures**, 1.73 mm given back in the middle (0.31 to 1.76 mm at 100 mm). Left as they were: `cup`,
  `cup_5` (grown all over: the slab would stand back behind a step), `ball_8`, `cup_4`, `cup_6`, `skier` (the raw model does not
  lie under them closely enough), `hockey_3`, `hockey_7`, `hockey_goalie_5`, `skier_8` (they stand on the sleeve of a stick or a
  ski that the raw model has not: they need the whole face), `hockey_6` (half of its face is a sleeve), `hockey_9` (cut by 0.6 %
  only, §22). Where a sleeve round a foot reached the ground (38 figures, `inside` above 0.12 in the plan; the swimmers' bare
  feet, `tennis_7`, `volleyball_6`), the raw model's foot goes on under the sleeve's rim: a welt 1.7 mm above the ground.
  Files grew from 814 to 912 MB (the slab comes from the raw model, not thinned); 113 842 triangles at the most.
* **The joint** (`mesh_tool.bottom_overlap`, `seat = bottom`): the base reaches 0.25 % of the size into the figure, 0.3 mm at the
  least (0.3 mm at 120 mm, before 0.96 mm). A flat sole joins the base at any depth. A rounded bottom (a customer's own model, a
  sphere) goes deeper in steps of 0.1 mm until the joint is 60 % of what the old depth gave, never past the old 0.8 %.
* A trophy made before keeps its figure and its base until it is made again; "Změnit jen podstavec" takes the figure kept beside
  it (`source.stl`), so only a new choice from the gallery has the whole shoes.

Tests: `TrophyFeetTest` (the goalkeeper stands 0.3 mm in the base, a sphere deeper and never past the old depth; one closed body,
150 mm). The pictures of the round: `C:\tmp\trofej_boty\` (not in git).
