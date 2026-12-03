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

## 12. Lettering on every base, round base with a flat plate (3 Dec 2026)

The owner: "máme kulatý podstavec s vystouplou rovnou plaketou? Nápisy by měly být možné na všech podstavcích", and the same day "hranatý s nápisem a s cedulkou mi přijdou stejné".

### 12.1 The bases

`TrophyMaker::TYPES = [square, plaque, round, round_plate, hexagon, column, none]`; `TrophyMaker::NAMED` is every one of them but `none`. The three new lettered bases are built by `mesh_tool.lettered_plinth` (`TROPHY_LETTERED`), only under a trophy (`extras.trophy`); `trophy_plinth()` answers for them too, so the height asked for is the height made (30 mm by default) like on the square plinth.

* **`round_plate`, "Kulatý s plaketou"**: the turned round plinth of §8 (foot, cap) with a flat plate on its front: a chord of the cylinder, its face 1.8 mm out of the cylinder at its middle (`ROUND_PLATE_PROUD`), at most 0.7 of the diameter wide (`ROUND_PLATE_CHORD`), its upper corners rounded. The plate runs from the bed up to under the cap: a plate that began above the foot would hang 8 mm in the air at its ends. Both lines are raised 1.2 mm on it, flat, exactly as on the square plinth. The plate is the base's colour, only the letters are the third part. A longer line makes the plate wider and with it the cylinder (`R >= plaque_w / 1.4`). The wrapped `round` base stays as it was.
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
