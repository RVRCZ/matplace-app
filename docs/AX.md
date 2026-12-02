# AX: Trophy (`/tools/trophy`), round 1 (2 Dec 2026)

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

## 2. Ready-made figures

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
