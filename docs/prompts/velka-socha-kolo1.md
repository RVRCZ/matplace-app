# Velká socha, kolo 1: stránka `/tools/giant`, řez do 300 cm, cena po dílech, zakázka se zálohou 60 % (zadání pro stavitele, 1. 12. 2026)

Roman (1. 12. 2026): „Velké tisky jsou populární, pokud to zvládneme spojit do praktického flow, tak jdeme do toho. Zákazník
zadá panďuláka, zvolí 3 m, zvětšíme, rozřežeme, spočítáme, ukážeme, tiskneme.“ Celé zadání je `docs/prompts/velka-socha.md`
(§0 co máme, §1 kolo 1, §3 technika řezu, §4 otázky s výchozími). Tohle je **prováděcí brief kola 1 = §1 + §3**. Kolo 2
(díly na více strojích, průběh, montážní PDF, doprava, sklad) staví jiná session ve větvi `feature/giant-farm`; rozhraní dat
je domluvené a je **závazné** (§A níž). Společný tvar stránek: `docs/prompts/spolecny-vzor-peti-cest.md` (vzor = busta).

Pracuješ ve worktree `C:\matplace-giant-wt`, větev `feature/giant-statue` (z origin/main 7dce4b02). `vendor` je skutečná
kopie, `node_modules` junction na `C:\matplace-app\node_modules`. **Nikdy** `php artisan migrate*`/`db:wipe` (testy si
sqlite v paměti migrují samy), nikdy dva běhy testů najednou, výstup testů vždy do souboru ve scratchpadu
(`php -d memory_limit=2G vendor/bin/phpunit --filter … > out.log 2>&1`), ne `| grep`. Žádný deploy, žádný push do main;
commituj po částech s `Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>`. Nic netiskni ve farmě. Nepiš do
`C:\matplace-giantfarm-wt` (cizí worktree).

## A. Rozhraní dat domluvené se session kola 2 (neměň bez dohody)

- **Zakázka**: `kind` zůstává `print`, bool sloupec `farm_orders.giant` (+ `parent_id`, `piece` pro kolo 2), migrace
  `2026_12_01_200000_farm_orders_giant_and_pieces`, `FarmOrder::isGiant()`/`isPiece()`/`pieces()`, `KIND_PIECE`,
  `waitsForOperator()` s větví pro giant – **už je ve větvi** (cherry-pick commitů kola 2: 629fd183, 2a357deb). Neměň je;
  `App\Domain\Farm\GiantPrints` (dílčí zakázky) je kolo 2 a neexistuje tu – nevolej ho.
- **Díly** = klíče dnešního life_size: `piece_1…piece_N` + `pins` (+ `keys` u rybiny); kolíky se tisknou také, proto má
  `part_plates` záznam i pro ně. Záznam: `{part, slot_id, color_id, copies: 1, n (číslo dílu; pins/keys null), layer (index
  buňky podél z, 0 = spodní; pins/keys null), minutes, grams, dims: {x, y, z} jak leží na podložce (parts_bbox)}`.
  `plates` = počet záznamů, `plates_done` 0, `est_minutes`/`est_grams` součty, `by_parts` true, `farm_color_id`,
  `farm_material_id`, `farm_printer_id` vyplněné (stroj = největší, který má tu cívku a vezme největší díl).
- **Soubor** řezu: ModelFile `origin tool`, `origin_ref life_size`, `tool_params.giant = true` (jen řez spuštěný stránkou
  `/tools/giant`; `/tools/edit?op=life_size` to nenastavuje a zakázka z něj není giant). `tool_params.report`: `map[]` zůstává
  `{n, part, cell[i,j,k], lo, hi, volume_mm3, down, number_at}` + nově `area_mm2`, `layer` (= cell[2]), `drains` (seznam
  [u, v] výpustí spodních dílů, jinak []); `joints`, `planes`, `bed`, `cells`, `hollow`, `grams` beze změny; nové
  `wall`, `pin_d`, `dropped` (drobky vyhozené, seznam {cell, volume_mm3}), `thin_share` (0–1). `tool_params.pieces[]` (dnes
  `name, tris, bbox`) dostane `volume_mm3` a `area_mm2` i pro pins/keys (`write_pieces`).
- **Cena**: `price['giant'] = {height_cm, parts, grams, minutes, days, boxes, parcel (bool: ≤ parcel_max_kg), deposit:
  {share, amount, rest, rest_paid_at}|null}`, `price['quote']['parts']` = odhad po dílech `[{part, minutes, grams, dims}]`.
- **Balné** `App\Domain\Farm\GiantPacking` (tvoje, kolo 2 ji jen volá): `boxes(float $grams): int`, `parcelAllowed(float
  $grams): bool`, `price(float $grams): float` (Kč bez DPH, krabice × `box_price_czk`). Config `config/farm.php` klíč `giant`:
  `['min_height_cm' => 50, 'max_height_cm' => 300, 'default_height_cm' => 180, 'max_parts' => 99, 'box_kg' => 10,
  'box_price_czk' => 60, 'parcel_max_kg' => 15, 'deposit_from_czk' => 15000, 'deposit_share' => 0.6, 'fill_factor' => 1.0,
  'days_machines' => 10, 'max_printers' => 0]` (**záloha 60 %**, Roman 1. 12. večer; `max_printers` čte kolo 2, 0 = všechny
  stroje). Nastavení v administraci farmy (`FarmSettings`, `config/farm.php` `settings`): `giant_bed` (klíč
  stroje, prázdné = největší stroj farmy přes `OrderService::largestBed()`), `giant_deposit_from` (Kč, výchozí 15000; 0 = bez
  zálohy). Každou hodnotu čti z nastavení/configu, nic natvrdo v kódu ani v JS.
- **Záloha**: `FarmOrder::dueNow(): float` (záloha, dokud `price.giant.deposit.rest_paid_at` je null, jinak `price_total`),
  `FarmOrder::restDue(): float`. `Wallet::hold` drží `dueNow()`; `OrderController::checkout` dostane chybějící částku přes
  `InsufficientCredit::missing()` sám. Doplatek: `OrderFlow::payRest(FarmOrder, ?float $expected)` (kredit; z karty přes
  `checkout` s `rest=1` → `Payment.context['rest']`; v `payFromCard` větev **nahoře před voláním pay()**), endpoint
  `POST farm/orders/{order}/rest`. Konec `pay()` od `$this->paying = …` dál **neměň** (kolo 2). Kolo 2 zablokuje předání a
  zásilku, dokud `restDue() > 0`.
- **Nesahej** na: `Dispatcher`, `OrderFlow` (mimo `payRest` a vrchol `payFromCard`), `FarmPrintJob`, `AgentService`,
  `PrepareFarmOrder`, `resources/views/admin/farm/*`, `resources/views/farm/_giant*`. Kolo 2 nesahá na: `PreSliceQuote`,
  `OrderService`, `Wallet`, `OrderController` pay/checkout, `routes api/giant/*`, `tools/giant*`, `giant.ts`, `ModelEditor`,
  `edit_tool.py`, `config/farm.php` (`giant`), `config/tools.php`, `config/landing.php`.

## B. Co už máme (čti před psaním)

- `app/Domain/Tools/ModelEditor.php` (FIELDS/CHOICES/FLAGS life_size, `bedOf`, `forTool`, `analyse` – mapa řezu bez řezu,
  `make` → `App\Jobs\EditModel` → `engines/python/edit_tool.py life_size`, `partsOf`, `report`). Python: `plan()` (roviny
  z bboxu a podložky, MAX_K), `split_solid()` (řez, kolíky PIN_D, rybina, čísla, položení), `hollow_solid()` (stěna,
  výpustě, límec u řezů KEEP_AT_CUT/COLLAR_DEEP), `life_size()`, `wall_for()`, `finish()`/`write_pieces()`, `analyse`
  s `height`. `tests/Feature/ModelEditTest.php` (reálný Python, přeskočí bez něj; řádek 201 čeká 422 pro height_cm 300 –
  přepiš na hodnotu nad novým maximem).
- Cena před řezem `docs/AN.md §27`: `App\Domain\Farm\PreSliceQuote` (`estimate`, `minutes`, `printable`, `family`),
  `OrderService::quoting/quoteFor/estimateInto/applyQuote/quoteForFile/priceFor`, `FarmOrder::quotable`, `OrderFlow::pay`
  (`$quoted`, `expectedTotal`, `Wallet::hold`), `OrderController::pay/checkout/payFromRequest`, `Wallet::hold/capture/
  giveBack/openHold`, `PriceCalculator`, `Shipping::parcelGrams/price/tooBig`, `FarmQuoteFlowTest`, `PreSliceQuoteTest`.
- Zakázka po dílech `docs/AN.md §17`, `docs/AL.md §14/§19`: `OrderService::create` (`$partColorIds`, `spoolsForParts`,
  `designParts`, `partPlatesOn`), `FarmOrder::partPlates/plateLayout/plateSpool`, `OrderController::store/pick`
  (`preselect`, `by_parts` z `pick()` řádek ~232: pro giant musí být true vždy).
- Stránka nástroje podle vzoru busty: `resources/views/tools/page.blade.php` (`more`, `barPrice`, `viewer-drop`),
  `tools/figure.blade.php` + `_figure_drop.blade.php` + `resources/js/calc/figure.ts` (fotka → `POST api/generate`
  kind figure, čekání, `Stage`), **můj díl (kolo 2 AI návrháře, docs/AV.md §8)**: `tools/part.blade.php`,
  `_part_drop.blade.php`, `_print_fields.blade.php`, `resources/js/calc/part.ts` (`priced()`/`quoted()`: rozpětí z
  `rough.ts` → pevná cena z `GET api/part/{t}/quote`, `goLabel` „Objednat za X Kč“ přes `part.go.price`, lišta
  `barPrice`), `App\Http\Controllers\Api\PartController` (`quote`, `later`), `App\Domain\Design\PartDesign::later`
  (e-mail „dáme vědět“ jako `IntakeRequest` status `later`, bez mailu), `ToolsController::part`, `config/tools.php`
  `'part'`, `config/landing.php` `next['part']` (každý nový nástroj potřebuje `next`, jinak padá
  `PageOptimizationTest` „tools without a where-next“), `tests/Feature/PartToolTest.php` (vzor testů stránky: cs/en/es,
  lišta, cena = cena zakázky).
- Prohlížeč `resources/js/calc/viewer.ts`: `setGeometry`, `setScale`, `setPlanes([{axis, at}])` (roviny řezu, nástroj
  split), `setBed`, `setPieces`, `setColor`. `tool_page.ts` `Stage` (`show`, `leave`, `go`, `fileResult`, `setStatus`).
- Nahrání souboru: `POST api/files` (`UploadController::store`, STL/3MF/OBJ/STEP…), stav `GET api/files/{uuid}` (nese
  `edit` = `ModelEditor::report` včetně `stage` během práce). Generování postavy: `POST api/generate` (`kind=figure`,
  `image`, `consent`, `target_mm`, `pedestal`; `GenerationController::store`), `GET api/generate/{token}` → `file`.
- Farma: `OrderService::largestBed()`, `printers()`, `FarmPrinter::fits/bedVolume/takesQuality`, `FarmSettings::get`,
  `FarmGate::open/offered`, `NextStep::direct`, `ToolVisibility`, `Palette::payload` (barvy), `FarmMaterial::density`.

## C. Řez do 300 cm (`ModelEditor` + `edit_tool.py`, §3 zadání)

1. `ModelEditor::FIELDS['life_size']['height_cm']` = `[5, 300, 40, 0.5]` (maximum z `config('farm.giant.max_height_cm')`,
   ne číslo v kódu – FIELDS je konstanta, tak přidej `ModelEditor::fields($op)` nebo při validaci přepiš max z configu;
   zvol nejmenší zásah, ale 300 nesmí být natvrdo na dvou místech). Nová pole life_size: `wall` `[0, 6, 0, 0.5]`
   (0 = auto podle výšky), `pin_d` `[0, 12, 0, 0.5]` (0 = auto), `min_piece_cm3` `[0, 50, 0, 0.1]` (0 = auto), volba `base`
   `['none', 'plate']`, flag `giant` (jen informace do tool_params, výchozí vypnuto). `bedOf`: beze změny.
2. Python `life_size`: `too_big` práh z parametru `max_mm` (stránka posílá `farm.giant.max_height_cm × 10`, výchozí 1000 jako
   dnes); **stěna podle výšky** `wall_for(h)`: h < 300 mm 2,0; ≤ 1000 3,0; ≤ 2000 4,0; nad 5,0 (plynule není třeba;
   parametr `wall` > 0 vyhrává); **výpustě** `drain_d` 10 mm, když h ≥ 1000 (plnění pískem), jinak dnešních 5; **kolíky**
   `pin_d` auto: 6 mm do 1000, 8 do 2000, 10 nad (délka 2,5× průměr; `KEEP_AT_CUT`/`COLLAR_DEEP` škálovat s kolíkem – límec
   musí kolík pojmout, viz komentář u konstant); `MAX_K` 6 → 9 (plan zkouší víc řezů na osu, 3 m postava s rozpaženýma
   rukama); **nad `max_parts` dílů** (parametr, výchozí 99) `Invalid("too_many_pieces")` ještě před řezem (z počtu buněk
   plánu) i po něm (skutečný počet kusů); **drobky**: kus s objemem pod `min_piece_mm3` (parametr; auto = max(2, 0,0002 %
   objemu modelu)) se nepřidá, jen zapíše do `notes["dropped"]` s varováním `small_pieces_dropped`; **tenké části**:
   v `hollow_solid` spočítej podíl povrchových buněk, kde největší vzdálenost dovnitř nedosahuje 2× stěny
   (`thin_share`), nad 0,15 varování `thin_parts` (řez je nezesiluje, stránka to řekne); **podstavec** `base == "plate"`:
   před vydušením přidej pod model válec o průměru max(300 mm, úhlopříčka půdorysu × 1,15) a výšce 30 mm (model na něm
   stojí; sjednotit, pak teprve hollow + řez, deska se tím vyduší a dostane výpustě = plní se pískem); do notes
   `base: {d, h}`. **Čísla** dál uvnitř na řezné ploše (dnešní `numbers`), **položení** řezem dolů (`lay`).
3. `write_pieces`: ke každému kusu `volume_mm3` a `area_mm2` (solid.volume(), surface_area()); `split_solid` do `map[]`
   `area_mm2`, `layer`, `drains` (výpustě, které leží v tom kusu: z `notes["hollow"]["drain_at"]` podle lo/hi v x, y a
   `cell[2] == 0`). `notes["wall"]`, `notes["pin_d"]`.
4. `EditModel`: `pieces` už ukládá celé `listed` (nové klíče projdou samy); `report` dostane nové klíče přes notes.
   `ModelEditor::report` beze změny.
5. **Čas**: 3 m postava musí projít pod 2 min na stavebním PC (CPU). Vyrob si zkušební postavu skriptem ve scratchpadu
   (trimesh: válec trupu, koule hlavy, válce rukou a nohou, ~50–100 k trojúhelníků, výška 200 mm) a změř
   `life_size` při 1 m, 2 m, 3 m (rovnou `python engines/python/edit_tool.py life_size …` s JSON parametrů). Když je
   řez nad 2 min, sniž rozlišení mřížky vydušení pro velké modely (`GRID_CELLS` podle výšky) nebo decimuj vstup (máme
   `THIN_TO`). Zapiš časy do docs.
6. `ModelEditor::analyse` life_size už vrací `planes`, `pieces`, `wall`, `scaled`, `hollow`: přidej `too_many` podle
   `max_parts` a vracej i `cells`. Stránka giant ale **neanalyzuje Pythonem** při každém pohybu posuvníku: roviny pro náhled
   počítá PHP (§D.3) – přenes `plan()` 1:1 do `App\Domain\Tools\CutPlanner::planes(array $ext, array $bed, int $maxK): ?array`
   (statická, testovaná proti Pythonu na třech boxech: stejné roviny).

## D. Stránka `/tools/giant` („Velká socha“)

Tvar busty (`tools/figure.blade.php` + `page.blade.php`): okno vstupu v prohlížeči, dlaždice, cena pod dlaždicemi, jedno
tlačítko, lišta na telefonu. Modul `resources/js/calc/giant.ts` (`bootGiant`), view `tools/giant.blade.php` +
`tools/_giant_drop.blade.php`, `ToolsController::giant`, API `App\Http\Controllers\Api\GiantController`, doména
`App\Domain\Tools\GiantStatue` (vstup, řez, odhad; žádná logika v controlleru), `config/tools.php` `'giant'` (route
`tools.giant`, intent create, categories `['images', 'parts']`? – zvol jako figure `images`), `config/landing.php`
`next['giant']` (related `figure`, `life_size`, `split`; blog `jak-vznika-busta-z-fotky`, `rozdeleni-a-vyduteni-3d-modelu`),
obrázek `tools.picture` klíč `giant` (použij obrázek figure, dokud není vlastní), SEO texty `lang/*/tools_seo` jako u
`part` (nadpis, lead, 3 jazyky), texty `lang/src/giant.json` → `scripts/lang_add.py` (cs/en/es, klíče `giant.*`).

1. **Vstup** (`_giant_drop`): **tři rovnocenné cesty vedle sebe v jednom okně, všechny vidět hned** (Roman 1. 12. večer:
   vlastní 3D model je rovnocenný s fotkou, ne schovaný pod odkazem): **Fotka** (celá postava; `POST api/generate` s `kind=figure`,
   `pedestal` `round` nebo `none` podle toho, co `BustStyles::allowed()` dovolí, `target_mm` 250, souhlas jako u busty
   `tools._consent_row`; limity generování platí), **Soubor** (STL/3MF/OBJ, `POST api/files`; i z Printables), **Dřívější
   návrh** (`GET api/giant/mine`: hotové soubory návštěvníka – účet nebo anonymní relace – z busty/postavy/mazlíčka
   (`origin generated`), nahrané a z nástrojů kromě life_size, nejvýš 12 posledních, s náhledem `files.preview`).
   Nápověda v okně: „Postava v celku, bez tenkých vyčnívajících částí (meč, anténa) – nebo počítejte s podpěrami.“
   Po vstupu se okno schová a model je na jevišti.
2. **Náhled**: zdrojový model zvětšený na zvolenou výšku (`viewer.setScale`) s **mřížkou řezů** `viewer.setPlanes` z
   `GET api/giant/plan?source=&height_cm=&base=` → `{planes, cells, parts_max (součin buněk), wall, bed, scaled, too_many}`
   (`CutPlanner` nad bboxem souboru × měřítko; podložka §D.6). Stavový řádek: „N dílů (odhad), X kg, asi D dnů“ – po změně
   výšky bez tlačítka (debounce 250 ms na `input`). Po řezu stejný náhled + text „rozřezáno: N dílů“ a tlačítko
   „Zobrazit díly“ (soubor řezu přes `files.stl`, `setPieces` jako kalkulace).
3. **Dlaždice v pořadí**: *Výška* posuvník `min_height_cm`–`max_height_cm`, krok 10, výchozí `default_height_cm` (180
   s poznámkou „jako člověk“); *Provedení* hladký / s podpěrami pro vyčnívající části (jen informace, uloží se do
   `tool_params.finish`); *Podstavec* bez / deska se závažím (`base` plate: „spodní díly se plní pískem výpustěmi“);
   *Barva* jedna (`tool-swatch` jako díl, `Palette`). „Další nastavení“ (`more`): stěna auto/3/4/5 mm, spoj kolíky/rybina,
   čísla na díly (ano), druh plastu (`_print_fields` bez počtu kusů – socha je vždy 1 ks; `copies` neposílej).
4. **Cena hned** pod dlaždicemi (`#giant-price`, `barPrice` do lišty): **před řezem rozpětí** z `GET api/giant/plan`
   (gramy = povrch souboru × měřítko² × stěna × hustota druhu × `fill_factor`, rozpětí ×0,85 … ×1,3; minuty
   `PreSliceQuote::minutes` na průměrný díl × počet buněk; cena přes `OrderService::priceOfEstimate(minutes, grams,
   printer, material, giant: true)` = `priceFor` nad neuloženou zakázkou se zadanými `est_*` – stejná funkce jako zakázka,
   balné v řádku fixed); **po řezu pevná cena** z `GET api/giant/{uuid}/quote?material=&color=` → `{total, currency,
   parts, grams, minutes, days, boxes, parcel, deposit}` (`OrderService::quoteForFile` rozšířené o giant: `quotable` true,
   `PreSliceQuote::estimate` větev giant = součet po dílech, viz §E). Pod cenou: „Tisk trvá asi N dnů, díly dostanete
   očíslované s kolíky a plánem sestavení.“ (`days` = ceil(minuty / 60 / 20 h / `days_machines`) – zapiš vzorec do docs);
   nad hranicí zálohy řádek „Nyní záloha 60 % = X Kč, zbytek před odesláním.“ (procento z nastavení); pod `parcel_max_kg` „doprava balíkem nebo
   vyzvednutí“, nad „doprava: paleta, cenu domluvíme, nebo vyzvednutí“ (text, doprava sama je kolo 2). Tlačítko
   **„Objednat za X Kč“** (klíč jako `part.go.price`), před řezem **„Připravuji díly…“** zašedlé s rozpětím vedle; při
   selhání §D.7. Pod tlačítkem: „Zatím nic neobjednáváte ani neplatíte…“ (`param.go.hint.order`) + „Potvrdíme do
   1 pracovního dne, materiál na vás objednáme.“
5. **Řez**: `POST api/giant/cut` `{source, height_cm, base, joint, numbers, wall, material}` → `GiantStatue::cut` →
   `ModelEditor::make($src, 'life_size', [... 'giant' => true, 'bed' => 'custom', 'bed_x/y/z' = podložka §D.6, 'max_mm',
   'max_parts'])` → fronta jako dnes (`EditModel`, `queue.interactive`). Odpověď `{uuid}`; stránka čte
   `GET api/files/{uuid}` každé 2 s (`edit.stage` → „připravuji díly: řežu / spoje / čísla…“), hotovo → quote. Spouští se
   **po puštění posuvníku** (`change`, ne `input`) a po změně podstavce/spoje/stěny, ne při každém pohybu; běží-li řez,
   další se nespustí, jen se zapamatuje poslední přání a spustí se po dokončení; výsledek starého řezu se zahodí
   (`seq`). Před spuštěním zkontroluj `plan.too_many` – řez se nespustí a stránka řekne „Snižte výšku, dílů by bylo přes
   99“. Throttle `throttle:12,60,giant-cut` (vlastní limiter, ne `throttle:intake`), navíc hostovi nejvýš 3 řezy za den
   (počítej přes `Track`/cache jako u generování – vyber nejjednodušší existující mechanismus; účet 10).
6. **Podložka řezu**: nastavení `giant_bed` (klíč stroje) → ten stroj, pokud je zapnutý a bere zákaznické zakázky; jinak
   největší stroj farmy (`OrderService::largestBed()`); od každé vodorovné strany odečti 2× `bed_margin_mm`; z `z` nic
   (`ModelEditor::bedOf` custom). Jedno místo: `GiantStatue::bed(): array{x,y,z,printer_key}`; `plan` i `cut` i `quote`
   ji berou odtud. Nikde 420 ani 250 natvrdo.
7. **Náhradní řešení** když řez selže (`file.status failed`, `error` too_many_pieces / too_big / edit_failed / tenké
   části): stránka to řekne hned (text podle kódu: „přes 99 dílů – snižte výšku“, „model má díry nebo příliš tenké
   části“) a nabídne **„Nahrát jiný model“** (zpět do okna vstupu) a **e-mail „dáme vědět, až to půjde“** (`POST
   api/giant/later` → `IntakeRequest` status `later` bez mailu; použij `PartDesign::later` přes společnou pomocnou metodu
   nebo ji zobecni – žádný slib člověka). Varování `thin_parts`/`small_pieces_dropped` z reportu se ukážou šedě pod cenou
   („tenké části doporučujeme tisknout s podpěrami“), nebrání objednávce.
8. **Objednat**: `Stage.leave` → `POST farm.orders.store` `{file: uuid řezu, from: 'tool', material}` (jako díl) →
   rovnou stránka zakázky (`NextStep::direct('giant')`). Převzetí čekající zakázky téhož návštěvníka a nástroje platí
   (AN §26.2). Když zakázku založit nejde, kalkulace jako u ostatních nástrojů (`mp_order_refused`).
9. Telefon: lišta `x-action-bar` s cenou (`barPrice`), náhled nahoře. Texty cs/en/es. Stránka při vypnuté farmě / bez
   přímé cesty: tlačítko „Přejít k tisku“ jako jinde. `IntakeRouter::TOOLS['giant']` **nepřidávej** (rozcestník dostane
   sochu v dalším kole, rozhodne Roman).

## E. Zakázka giant (cena, založení, schválení, záloha)

1. `OrderService::create`: soubor s `tool_params.giant` → `giant => true`, `by_parts => true`, `part_plates` pro **všechny**
   díly souboru (`designParts` = `ModelEditor::partsOf`: piece_*, pins, keys) se záznamy podle §A (minutes/grams/dims/n/layer
   z `PreSliceQuote` po dílech), `plates` = počet, `copies` 1 (víc kusů odmítni `FarmRefusal('giant_one')`), stroj =
   největší, který bere kvalitu a vezme největší díl (`fits` na `parts_bbox`), kind `print`. **Rozměry pro výběr stroje**:
   všude, kde se dnes bere bbox souboru (`create` → `printerAndMaterialFor($dims)`, `offeredColors`, `machineFor` →
   `availableSlots` – filtr `fits(bbox)` a `enough` podle `est_grams` celé zakázky; volá je `OrderFlow::pay` a stránka
   zakázky), musí giant zakázka použít **bbox největšího dílu** (`FarmOrder::fitDims()` / `ModelFile::largestPartDims()`:
   z `parts_bbox` největší díl podle nejdelší strany, otočený jak leží) a **`enough` = true** (zásobu materiálu řeší
   schválení obsluhou, ne cívka; `reservedGrams` cívek upraví kolo 2). Jinak `pay()` skončí `color_gone`/`filament_low`
   (upozornění session kola 2). Ověř testem 5 (platba projde). `OrderController::pick`:
   giant → `by_parts` true, všechny díly v jedné barvě (zvolené na stránce `color`, pošli ji přes `store` jako `color`
   nebo `preselect` – zjisti, co `store` už bere). Zakázka giant se **nepřevezme** jako podtácek? – ano převezme (stejný
   nástroj, nezaplacená, bez řezu), to je stávající chování.
2. `FarmOrder::quotable()`: giant → true (díly jsou každý tisknutelný; celek v jednom souboru by `printable` odmítl).
   `PreSliceQuote::estimate`: giant → `estimateParts($order, $printer, $material)`: pro každý díl gramy =
   `volume_mm3 / 1000 × hustota druhu (FarmMaterial::density, jinak katalog) × fill_factor`, minuty = `minutes(gramy,
   výška dílu jak leží (parts_bbox z), plocha dílu cm² (pieces[].area_mm2), supports s jako dnes, rodina stroje, kvalita)`;
   `pins`/`keys` z `pieces[]` stejně; součty + `inputs.parts[]`. Více kusů (`copies`) u giant není.
3. `OrderService::priceFor`: giant → `fixed_fee` + `GiantPacking::price(est_grams)` (balné v řádku fixed, `price['giant']`
   podle §A, `boxes`, `parcel`); `withStatuePrice` se giant netýká (soubor je `tool`, ověř testem, že pásmo sošky
   nepřepíše cenu); `deposit` když `print_total ≥ giant_deposit_from` (v Kč; v EUR přepočti kurzem `Money`) a nastavení
   > 0: `amount = round-up(total × share)` na celé koruny/desítky podle `rounding`? – ne: na celé Kč nahoru, `rest = total
   − amount`. `FarmOrder::dueNow()/restDue()`.
4. **Platba**: `Wallet::hold` drží `dueNow()` (ne `price_total`); `InsufficientCredit` s tou částkou; `openHold` dnes
   bere poslední HOLD bez CAPTURE – doplatek je druhý HOLD řádek s poznámkou `rest`, `capture` jeden CAPTURE pokryje
   oba (součet), `giveBack` sčítá všechny řádky (vrátí zálohu i doplatek, co bylo drženo). Přepiš `openHold` tak, aby
   `hold()` druhé držení odmítlo jen pro stejnou část (záloha dvakrát), ale `holdRest()` prošlo. `OrderFlow::payRest(order,
   expected)`: jen zaplacená giant zakázka s `rest > 0` a `rest_paid_at null`, drží `rest` (`Wallet::holdRest`), zapíše
   `price.giant.deposit.rest_paid_at`, událost `rest paid`. Karta: `OrderController::checkout` s `rest=1` → `Payment`
   s `context['rest' => true]` na částku `restDue()`; webhook → `OrderFlow::payFromCard` **nahoře**: `if (!empty($context
   ['rest'])) return $this->payRestFromCard($payment)`. `expected_total` u první platby zůstává **celková** cena
   (zákazník ji viděl), účtuje se záloha. Stránka zakázky: pod cenou „Zaplatíte zálohu X Kč, zbytek Y Kč před odesláním“
   (`OrderController::describe` → `state.deposit`), po zaplacení zálohy „Záloha zaplacena, doplatek Y Kč“ s tlačítkem
   „Doplatit“ (kredit; karta přes checkout rest) – **jen v `farm.ts` bloku ceny a platby, bez zásahu do bloku průběhu**
   (ten je kolo 2). `price.deposit` pod hranicí nebo s nastavením 0 = null a všechno jako dnes.
5. **Schválení**: `waitsForOperator` (z cherry-picku) → zaplacená giant zakázka zůstane `paid` do schválení; stránka
   zakázky říká „Potvrdíme do 1 pracovního dne, materiál na vás objednáme“ (`describe` → `state.giant = {parts, grams,
   days, approval: true}`; text v bloku ceny, ne v bloku průběhu). Mail obsluze `adminPaid` dostane situaci `approval`
   automaticky, pokud `pay()` končí ve větvi approval – neměň `pay()`, jen ověř testem, co se děje: v kole 1 jde zaplacená
   giant zakázka dnešní cestou `uploaded` → `PrepareFarmOrder` po dílech → po řezu `waitsForOperator` → zůstane `paid`.
   To je záchranná síť do nasazení kola 2, napiš to do docs.
6. Admin: nic nového (blok dílů a zásoba = kolo 2). Jen ověř, že admin stránka zakázky giant **nepadá** (test GET).

## F. Testy a ověření

- `tests/Feature/GiantStatueTest.php` (FakePython? – ne: řez je reálný Python jako `ModelEditTest`, přeskočí bez Pythonu;
  cenové a zakázkové testy ale nesmí záviset na Pythonu: vyrob ModelFile life_size **ručně** (`tool_params` s `giant`,
  `parts`, `parts_bbox`, `pieces` s volume/area, `report.map`) a soubor STL ze dvou krychlí ve storage):
  1. stránka cs/en/es: okno vstupu, dlaždice, lišta, texty, `config/tools`, `landing next`, sitemap;
  2. `GET api/giant/plan`: roviny z `CutPlanner` = počet buněk, `too_many` nad 99, rozpětí ceny > 0, nikde 420/250 (podložka
     z nastavení `giant_bed`, pak z největšího stroje);
  3. `GET api/giant/{uuid}/quote` = součet dílů (`PreSliceQuote::estimateParts` ručně: 2 díly + pins), `days`, `boxes`,
     `parcel` false nad 15 kg, `deposit` nad hranicí / null pod hranicí a při nastavení 0;
  4. `POST farm/orders` se souborem giant → zakázka `giant`, `by_parts`, `plates` = díly včetně pins, `est_*` součty,
     `price_total` = cena ze stránky na haléř, `copies` 2 odmítnuto;
  5. platba kreditem nad hranicí: drží se záloha, `restDue` = zbytek, `payRest` doplatí, `capture` po dokončení pokryje
     obojí; zrušení po záloze vrátí zálohu; pod hranicí celá částka jako dnes (FarmQuoteFlowTest nesmí zčervenat);
  6. zaplacená giant zakázka čeká na schválení (`waitsForOperator`), `approve` → queued;
  7. `later` uloží IntakeRequest `later` bez mailu; `cut` nad 99 dílů (plan) odmítne 422;
  8. `CutPlanner::planes` = Python `plan` na třech boxech (Python test, přeskočí bez něj).
- `ModelEditTest`: výška 300 projde, 301 ne; stěna podle výšky (analýza vrací `wall` 3/4/5), `volume_mm3`/`area_mm2`
  v `pieces`, `drains` 10 mm u metrového modelu, `too_many_pieces` při malé podložce.
- Běž sady: GiantStatueTest, ModelEditTest, FarmQuoteFlowTest, FarmSliceOnDemandTest, PartToolTest, ToolPageTest,
  PageOptimizationTest, HomeCreateDirectTest, ToolsFlowTest, ByPartsCalculationTest, StandPartsFarmTest, PreSliceQuoteTest
  – po souborech, nikdy souběžně, `npm run build`, `npx tsc --noEmit`, `vendor/bin/pint --test` na změněných souborech.
- Prohlížeč: snímky `C:\tmp\giant_desktop.png` a `C:\tmp\giant_phone.png` (Playwright venv
  `C:\Users\roman\Desktop\video\reklama-figurka\tools\venv\Scripts\python.exe`; místní server `php -S` z `public/` s
  `-d variables_order=EGPCS` nad `.env` worktree – pokud není databáze, vykresli stránku přes pomocný test jako u dílu
  a servíruj staticky; `/api/**` namockuj v Playwrightu, nejdřív catch-all 404, pak konkrétní cesty) – první snímek
  **co nejdřív** (hned po §D.1–D.4 se zamockovaným plánem), ať ho koordinátor může ukázat Romanovi; napiš do závěrečného
  hlášení, kdy vznikl.
- Docs: nová `docs/AW.md` „Velká socha“ (kolo 1: data §A, vzorce ceny a dnů, časy řezu, rozhraní API, co je záchranná síť,
  otázky §4 zadání s použitými výchozími), odkaz z `docs/README` nebo indexu, pokud existuje.

## G. Pořadí práce a commity

1. cherry-pick kola 2 (nebo stub §A) → 2. §C Python + ModelEditor + CutPlanner + ModelEditTest (commit) → 3. §E cena,
zakázka, záloha + testy 3–6 (commit) → 4. §D stránka, JS, texty, config, snímek (commit; snímek do C:\tmp hned) →
5. docs, celé sady, pint, build (commit). Hlášení na konci: hash každého commitu, co prošlo, co ne a proč, časy řezu,
odchylky od briefu, otázky pro Romana.
