# Trofej `/tools/trophy`, kolo 1 (prováděcí brief pro stavitele, 2. 12. 2026)

Zadání Romana je `docs/prompts/trofej.md` (čti první, §1–§5). Tohle je prováděcí upřesnění. Větev `feature/trophy` z origin/main
856e1de7 ve worktree `C:\matplace-activity-wt` (vendor reálný, node_modules junction, `.env` s `PYTHON_BIN` = engine Python s trimesh,
manifold3d, fast_simplification; OpenSCAD na PC NENÍ). Main už má hranatý styl, výšku podstavce a stabilitu (docs/X.md §9, docs/AF.md
§10, `PedestalChanger`, `engines/python/mesh_tool.py` + `pet_kind.py`), velkou sochu (docs/AW.md) a návrhář dílů (docs/AV.md).

Pravidla: žádné `php artisan migrate*`/`db:wipe`; testy po souborech do logu ve scratchpadu (`php -d memory_limit=2G vendor/bin/phpunit
tests/Feature/<File>.php > <scratch>/x.log 2>&1`), nikdy dva běhy naráz (figura/mazlíček/trofej volají skutečný Python – minuty);
commit po každé části s `Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>`, `git status` před commitem; komentáře a docs
anglicky, texty zákazníka cs/en/es (`lang/src/<name>.json` → `python -I scripts/lang_add.py <file>`; po sloučení s cizí větví klíče
dedupnout – JSON parse duplicitu nehlásí), commit messages česky. Pint jen na vlastní soubory, cizí hunky vracet. Žádný placený
generátor (testy mají FakeAssistant a FakeGenerator), nic netisknout. Python ve scratchpadu spouštěj s `-I` jen když nepotřebuje balíčky
enginu; měřicí skripty nikdy do repa a ne pojmenované jako stdlib modul.

## A. Co skládáme (čti před psaním)

- Figura z fotky: `GenerationController::store` (kind bust/figure/pet, `style` smooth/lowpoly|pet styly, `faces`, `pedestal`,
  `pedestal_name`, `pedestal_dedication`, `name_side`, `pedestal_h`, `target_mm`, consent), `GenerateModel` → `ModelNormalizer` →
  `mesh_tool.py main` (extras: cut, height, tidy, source_out, pet, style, faces, ped_h, pedestal, name, dedication, parts…),
  `ModelPainter::auto` (paleta `engines.paint.auto_palette_lowpoly` zlatá/černá/zlatá pro `lowpoly_faces` v reportu),
  `PedestalChanger::change/changePet` (jiný podstavec, jméno, věnování, výška bez nové generace – ze `source.stl` u souboru),
  `ModelFileController::pedestal` (POST api/files/{uuid}/pedestal), `PedestalChanger::heightRange`, `tools/_look_controls.blade.php` +
  `resources/js/calc/look_controls.ts`, `figure.ts` (celý tok fotky, stale/„Použít změny“, present()).
- Stránky podle vzoru: `tools/page.blade.php` (`more`, `barPrice`, `viewer-drop`, `noQty`), `tools/giant.blade.php` + `_giant_drop.blade.php`
  + `resources/js/calc/giant.ts` (okno se třemi rovnocennými cestami: fotka / soubor / dřívější návrh – vzor pro trofej), `tools/part.ts`
  (`priced()/quoted()`, „Objednat za X Kč“), `docs/prompts/spolecny-vzor-peti-cest.md`. Nový nástroj potřebuje `config/tools.php`,
  `config/landing.php` `next` (jinak padá PageOptimizationTest), `lang/*/tools_seo/<tool>.php`, obrázek (`tools/picture.blade.php`
  mapa náhrad: trophy → figure, dokud není vlastní), `routes/web.php` (`/tools/trophy`, `api/trophy/*` s vlastními limitery).
- Zakázka: `OrderService::create` (by_parts/`part_plates`, `designParts` = `ModelEditor::partsOf` jen pro `ModelEditor::KINDS`/Art –
  nový druh `trophy` se musí dopsat), `OrderService::partStl($file, $part)` (STL dílu z `files/<uuid>/parts/`), `PrepareFarmOrder`
  (větev by_parts ~ř. 237–260: podložka na díl; `prepareOnePlate` ~ř. 940: malovaný model s výměnami filamentu na jedné podložce),
  `PaintedColors`, `OrderFlow::pay` (`painted_one_plate`: malovaný + by_parts se dnes odmítá – u série to musí projít, viz §C),
  `StatuePrice::forOrder/kindOf` (pásmo podle velikosti, `withStatuePrice` v `priceFor`), `PreSliceQuote`, `OrderService::quoteForFile`
  (závazná cena před zakázkou), `overrideByAdmin` (cena rukou obsluhy), `Shipping::INDIVIDUAL`, `OrderFlow` maily obsluze (`adminPaid`,
  `notifyCustomer`), `IntakeRequest` status `later` (PartDesign::later) jako vzor poptávky bez platby.
- Testy vzor: `LowpolyAndBaseHeightTest` (reálný Python na `tests/Support/MeshFixtures`, realistické rozměry), `PetFigurineTest`,
  `FigureToolTest`, `GiantStatueTest` (stránka cs/en/es, plán, cena = cena zakázky na haléř), `StatuePriceTest`.

## B. Hotové figury (galerie)

`engines/python/trophy_figures.py` – generátor šesti figur z primitiv (trimesh/manifold): **míč** (koule se švy jako mělké drážky),
**pohár** (rotační profil: číše, stopka, patka, dvě ucha z torusových oblouků ≥ 4 mm), **hvězda** (pěticípá, extrudovaná 12 mm, hrany
zkosené), **medaile** (disk ⌀ 60 s okrajem a stuhovým očkem), **jízdní kolo** (stylizovaná plastika: dva kotouče s paprsky jako plné
výseče, rám z plných profilů, vše ≥ 2,5 mm při výšce 100 mm – žádné dráty), **běžec** (stylizovaná silueta z 2D polygonu, extrudovaná
8 mm, nohy a paže spojené s tělem, ≥ 2,5 mm). Každá ~100 mm vysoká, rovná spodní plocha na z = 0, vodotěsná, jedno těleso (ověř
`MeshRepair::check`). Skript jednou spusť a STL ulož do `resources/trophy/<key>.stl` (commitovat; velikost držet pod ~1 MB na kus –
rozlišení přiměřené) + `resources/trophy/<key>.png` náhled (matplotlib offscreen, zlatá) pro galerii. Klíče: `ball, cup, star, medal,
bicycle, runner`; `App\Domain\Tools\TrophyGallery` (seznam, cesty, texty `trophy.figure.<key>` cs/en/es, test že každé STL je vodotěsné
a stojí na z = 0).

## C. Výroba trofeje a série (`App\Domain\Tools\TrophyMaker`)

1. **Zdroj figury**: (a) fotka → `GenerationController::store` jako dnes (kind podle volby na stránce: osoba = `figure`/`bust`, zvíře =
   `pet`; style/faces/pedestal/pedestal_h/name/dedication z dlaždic) – výsledek je **první kus**; (b) galerie → `TrophyGallery` STL;
   (c) vlastní model → `POST api/files` (UploadController). Pro (b) a (c) není GenerationRequest: `TrophyMaker::make(ModelFile $source,
   array $options)` volá `ModelNormalizer::toPrintableStl($sourceStl, $out, $target, false, ['pedestal','solid'], extras)` s extras jako
   `GenerateModel` pro `figure` (height true, tidy, pedestal, name, dedication, ped_h, style, faces, parts, source_out) a založí ModelFile
   `origin tool`, `origin_ref 'trophy'`, `tool_params {trophy: {source uuid, style, faces, pedestal, pedestal_h, name, dedication, name_side},
   lowpoly, pedestal, …}` + `ModelPainter::process` (auto barvy). Změna podstavce/jména u (b)/(c) = další `make` ze `source.stl`
   (bez generace); u (a) `PedestalChanger` jako dnes.
2. **Série** (`TrophyMaker::series(ModelFile $first, array $names)`): pro každé jméno (řádek „Jméno; druhý řádek“) jeden soubor
   podstavce z téhož `source.stl` (PedestalChanger::change/changePet u generované figury, `make` u ostatních) – generátor se volá
   **jednou**. Výsledek = **jeden ModelFile série**: `origin tool`, `origin_ref 'trophy'`, `tool_params.series = [{n, name, dedication,
   file uuid}]`, `parts = ['piece_1', …, 'piece_N']`, každý kus jako `files/<uuid>/parts/piece_n.stl` (+ `.parts` mapa barev kusu
   z ModelPainter), `pieces`/`parts_bbox` jako u ModelEditoru; `original.stl` = první kus (náhled). Dopiš `trophy` tam, kde se díly
   čtou (`ModelEditor::partsOf`/`OrderService::designParts`, `partStl`, `ModelFile::parts`). Max 50 jmen (422 nad).
3. **Zakázka série** = jedna zakázka po dílech: `copies 1`, `by_parts true`, `part_plates` = kus na podložku (dva kusy na podložku, když se
   vejdou, je bonus – ne nutné), každý kus **malovaný ve svých barvách** (zlatá figura, černý podstavec, zlatý nápis): v `PrepareFarmOrder`
   větvi by_parts připrav podložku kusu přes tutéž cestu jako malovaný model na jedné podložce (`prepareOnePlate` s filamentovými výměnami
   podle `.parts` kusu; stroj s měničem cívek – `machineFor`/`availableSlots` nabídnou jen stroje, které 3 barvy zvládnou), `OrderFlow::pay`
   odmítnutí `painted_one_plate` pro sérii trofejí nesmí platit (kus = podložka, barvy = výměny). **Když se to v rozumném čase nepovede**
   (napiš, kde jsi skončil), záložní plán: série = N zakázek svázaných `tool_params.series_token` + `note` „Série trofejí 1/N“, stránka
   je založí najednou, souhrn (cena, sleva) ukáže nad nimi; obsluha vidí jedno číslo série v poznámce. Zapiš do docs, co platí.
4. **Číslo kusu** = pořadí jména; na stránce zakázky a v administraci seznam jmen (admin blok jen řádky, žádné PDF).

## D. Stránka `/tools/trophy` („Trofej“)

1. Okno vstupu v prohlížeči (vzor `_giant_drop`): **Fotka** (osoba / zvíře přepínač, souhlas, consent jako figura), **Hotová figura**
   (galerie 6 dlaždic s obrázky), **Vlastní model** (STL/3MF/OBJ). Po vstupu model na jevišti (galerie/vlastní: hned `make` s výchozími
   volbami, generace: tok jako figure.ts – dots, follow, present).
2. Dlaždice v pořadí: **Styl** hladký/hranatý (+ Hrubost), **Velikost** (výška figury 80–200 mm, výchozí 120), **Podstavec** (typy jako
   dnes podle druhu zdroje: pet oval/round/plaque, figura round/square/plaque/column…, výchozí `plaque`; výška `_look_controls` + věta
   stability), **Nápis** (1. řádek, 2. řádek, strana), **Barvy** (figura / podstavec / nápis, výchozí zlatá–černá–zlatá z `auto_palette_lowpoly`;
   změna = `ModelPainter` paleta pro tento soubor – pokud painter umí jen auto, nabídni jen výchozí a napiš to), „Další nastavení“ sbalené
   (materiál). Každá změna podstavce/nápisu/výšky = nový soubor bez generace (debounce 500 ms po puštění), styl/velikost u fotky = nová
   generace (jako figure „Použít změny“ vs nová generace – použij `stale()` logiku figure.ts, nebo jednodušeji vlastní).
3. **Série se jmény**: textarea „Kolik kusů a jaká jména“ (řádek = kus; „Jan Novák; Hráč sezóny“), prázdná = počet kusů z pole Kusů;
   pod ní seznam řádků s kontrolou délky: `GET api/trophy/fit?pedestal=&pedestal_h=&target_mm=` vrátí `max_chars` pro 1. a 2. řádek
   (z šířky čela cedulky a průměrné šířky znaku Montserrat bold ≈ 0,62 em při cap z `pet_kind`/`mesh_tool` – konzervativně, bez Pythonu);
   řádek nad limit označ červeně hned a tlačítko objednávky zablokuj s větou. Max 50 řádků.
4. **Cena hned** (`GET api/trophy/{file}/quote?count=&material=`): 1 ks = pásmo `StatuePrice` podle velikosti (jako `_statue_price`);
   N ≥ 2 = spočítaná cena před řezem za N kusů (`OrderService::quoteForFile`-like nad souborem série, bez pásma) + řádek **„Sleva za
   sérii: X Kč“** = pásmo×N − výpočet; když výpočet ≥ pásmo×N → `inquiry: true`: cena se neukáže, tlačítko „Poslat poptávku“, věta
   „U této série vám cenu pošleme do 1 pracovního dne.“ Tlačítko jinak „Objednat za X Kč“ (`part.go.price`), lišta na telefonu.
5. **Objednat**: série → nejdřív `POST api/trophy/series` (vyrobí kusy; stav polling `api/files/{uuid}` jako giant), pak
   `POST farm.orders.store` `{file: série, from: 'tool'}` → zakázka s cenou (`priceFor`: trofej N ≥ 2 bez `withStatuePrice`,
   `price['series'] = {pieces, tier_total, discount, inquiry}`; `quoting` platí). **Poptávka** (`inquiry`): zakázka se založí v
   `awaiting_choices` s `price['series']['inquiry'] = true`, stránka zakázky místo platby řekne větu, obsluze mail (jako `adminPaid`
   situace, nový klíč `series_inquiry`), admin nastaví cenu `overrideByAdmin` → zakázka dostane cenu a zákazník platí (ověř, že
   `overrideByAdmin` to umí u čekající zakázky; když ne, nejmenší doplnění).
6. Texty cs/en/es (`lang/src/trophy.json`), SEO (`tools_seo/trophy.php`), `config/tools.php` `'trophy'` (categories images, names),
   `config/landing.php` next (related figure, pet, sign), card picture (figure).

## E. Testy `tests/Feature/TrophyTest.php` (realistické rozměry: podstavec 60–130 mm, figura 80–200 mm; Python skutečný, skip bez něj)

Stránka cs/en/es bez holých klíčů (dlaždice, okno, série, lišta); galerie: 6 STL vodotěsných na z = 0, `make` z míče → soubor s plaketou
a nápisem, zlatá/černá/zlatá, bez generátoru (FakeGenerator nevolán); vlastní model → `make` → zakázka; 1 ks = pásmo (StatuePrice);
3 ks = výpočet + `discount` = pásmo×3 − výpočet (čísla z `priceFor` na haléř = stránka); výpočet ≥ pásmo×N (nastav `statue_prices`
nízko) → `inquiry`, žádná platba (pay → 422), mail obsluze; série 3 jmen z fotky → generátor volán jednou, 3 soubory podstavce, série
`parts` 3, zakázka by_parts 3 podložky (nebo záložní plán: 3 zakázky se `series_token`); příliš dlouhé jméno → `fit` říká limit a
`series` 422; 51 jmen → 422. Dál spusť po souborech: PetFigurineTest, FigureToolTest, LowpolyAndBaseHeightTest, StatuePriceTest,
StatuePricePageTest, ToolPageTest, PageOptimizationTest, HomeCreateDirectTest, FarmQuoteFlowTest, FarmOnePlateTest; `tsc`, `npm run
build`, pint na vlastních souborech.

## F. Snímky, docs, hlášení

První snímek co nejdřív (mock API stačí): `C:\tmp\trophy_desktop.png`, `C:\tmp\trophy_phone.png` (Playwright venv
`C:\Users\roman\Desktop\video\reklama-figurka\tools\venv\Scripts\python.exe`; stránka přes `php -S 127.0.0.1:8099 -t public -d
variables_order=EGPCS`, nebo statické HTML z pomocného testu) – jakmile existují, pošli jednu řádku na `main`; po skončení snímek skutečného
toku, pokud jde (galerie míč → plaketa → cena). Docs: `docs/AX.md` „Trofej“ (co, data série, cena/sleva/poptávka, záložní plán, limity).
Hlášení: hashe, testy (počty, červené proč), odchylky, otázky pro Romana, cesty snímků.
