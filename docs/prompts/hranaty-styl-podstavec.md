# Hranatý (low-poly) styl pro mazlíčka, postavu a bustu + nastavitelná výška podstavce (zadání pro stavitele, 1. 12. 2026 večer)

Roman poslal fotku: zlatý low-poly medvěd na černém podstavci s cedulkou „Hráč sezony U20“ – „u mazlíčků tenhle styl umíme?“ → „ano,
zadej“; a „umíme nastavovat výšku podstavce?“ → dnes ne, je pevná. Větev `feature/lowpoly-style` z origin/main 5709a444 ve worktree
`C:\matplace-activity-wt` (vendor reálný, node_modules junction, `.env` s `PYTHON_BIN` = engine Python s trimesh, fast_simplification,
pymeshfix). Nejdřív část A (styl), pak B (výška podstavce), nakonec C (vzorek pro Romana). Nenasazovat, nepushovat do main.

Pravidla: žádné `php artisan migrate*`/`db:wipe`; testy po souborech do logu ve scratchpadu (`php -d memory_limit=2G vendor/bin/phpunit
tests/Feature/<File>.php > <scratch>/x.log 2>&1`), nikdy dva běhy naráz (testy mazlíčka a busty volají skutečný Python a trvají
minuty); commit po každé části s `Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>`; `git status` před commitem; komentáře a
docs anglicky, texty zákazníka cs/en/es (`lang/src/<name>.json` → `python -I scripts/lang_add.py <file>`), commit messages česky.
Pint jen na vlastní soubory a vracej hunky, které by přepsaly cizí řádky (importy). Nic netiskni, nevolej placené generátory (testy
mají FakeAssistant a falešný generátor; skutečný Tripo/Meshy se nevolá).

## Co už máme (čti před psaním)

- Generování: `GenerationController::store` (validace `kind` bust/figure/pet, `style` jen pro mazlíčka `PET_STYLES` realistic/miniature/
  cartoon, `roughness` 1–3 jen u miniatury, `pedestal`, `pedestal_name`, `pedestal_dedication`, `target_mm`), `GenerationService::fromPhoto`
  (`$more`: style, roughness, name_side…), `App\Jobs\GenerateModel` (po generátoru volá `ModelNormalizer` s extras: cut, height, tidy,
  source_out, full_out, pet, style, roughness, parts…), Python `engines/python/mesh_tool.py` (`main`: orientace, řez busty, `pet_kind.thicken`
  u miniatury, `source_out` = uzavřená figura bez podstavce, `trim_loose`, podstavce `pedestal_mesh`/`socle_mesh`/`antique_mesh`/
  `classic_*`, výška podstavce busty/postavy `ped_h = max(3.0, target * 0.05)` ~ř. 2158, `plaque` = vyšší plinta s textem `ped_h * 2.6`
  min. 12 mm; `parts` = díly figure/base/name pro automatické barvy), `engines/python/pet_kind.py` (`stand`: oval/round/plaque/none,
  `pedestal_height` v note, `_text` nápis, `raised_feet`), `App\Domain\Generation\PedestalChanger` (`change`/`changePet`: jiný podstavec,
  jméno, věnování bez nové generace – ze `source.stl`; `tool_params.pedestal/name/dedication/sink/cut_shift/pitch`), `ModelPainter::auto`
  (automatické barvy figura/podstavec/nápis; `farm.order.auto_part`).
- Decimace: `engines/python/decimate_tool.py` (kvadratické slučování po tělesech, `cleanup`, `mend`, kontrola vodotěsnosti a odchylky;
  `App\Engines\Mesh\MeshDecimator` ho volá před řezem) – pro styl použij tytéž funkce (import z decimate_tool nebo přesun do mesh_tool),
  cíl = počet plošek.
- Stránky: `resources/views/tools/pet.blade.php` (krok „Styl“: dlaždice stylů `$styles`, `#pet-roughness` jen u miniatury), `tools/figure.blade.php`
  (busta / celá postava, podstavce `BustStyles`, bez kroku stylu), `resources/js/calc/figure.ts` (jeden skript pro obě stránky: `pick('style')`,
  `roughness`, `rebase` = změna podstavce přes `POST api/files/{uuid}/pedestal`, `cut_controls`), `tools/_figure_drop.blade.php` (okno v prohlížeči),
  společný vzor `docs/prompts/spolecny-vzor-peti-cest.md` (dlaždice v pořadí jak to vypadá → velikost → barvy).
- Viewer `resources/js/calc/viewer.ts`: `setGeometry(geom, scale, kind, regions, faces, plain)` – `kind === 'generated'` = socha: `mergeVertices` +
  hladké normály (`sculpture`), jinak `creaseNormals(geom, 38°)`; `faces` = barvy dílů (`FacePaint`). `Stage.show/fileResult` v `tool_page.ts`
  (`Shown {scale, kind, regions, faces, pieces, plain}`).
- Testy: `tests/Feature/PetFigurineTest.php` (reálný Python; styly, miniatura, podstavce, změna podstavce bez generace), `FigureToolTest.php`
  (busta, podstavec a jméno), `BustStylesTest.php`, `BustCutControlsTest.php`. Docs mazlíčka `docs/X.md` (§8 páníček), busty `docs/AF.md`.

## A. Styl „hranatý“ (low-poly)

1. **Nabídka**: čtvrtý styl `lowpoly` pro mazlíčka (`PET_STYLES`), a nový krok/dlaždice **Styl** na stránce busty/postavy: `smooth`
   (hladký, výchozí) / `lowpoly` (hranatý) – pole `style` u všech tří druhů (validace: pet realistic/miniature/cartoon/lowpoly, bust+figure
   smooth/lowpoly; výchozí jako dnes). Pod dlaždicí u hranatého posuvník **„Hrubost“** = cílový počet plošek `faces` 300–3000, krok 100,
   výchozí 1200 (text: „méně plošek = hranatější“); u miniatury zůstává dnešní `roughness`. Mazlíček s páníčkem = jen realistic (jako dnes).
   Dlaždice stylu podle společného vzoru (jak to vypadá → velikost → barvy); okno v prohlížeči (`_figure_drop`) stejnou volbu nepotřebuje.
2. **Výroba**: generátor jako u realistického (žádný nový generátor, žádné volání navíc); v `mesh_tool.py` se **hotová uzavřená figura před
   podstavcem** (tam, kde se exportuje `source_out`, a u busty před `cut`? – ne: řez busty nejdřív, pak hranatost na řezané figuře, aby řez
   zůstal rovný; u mazlíčka po `thicken`/thinnest) zjednoduší kvadratickým slučováním hran na `faces` plošek (`simplify_quadric_decimation`
   přes fast_simplification, jako decimate_tool), po decimaci `cleanup` + `mend` (fins, díry, pymeshfix) a kontrola: vodotěsná, jedno těleso,
   objem do ±3 % – jinak zkus 2× plošek, pak nech hladkou a zapiš `lowpoly_error` do note (stránka to řekne šedě, nevadí). Výsledná figura jde
   do `source.stl` (změna podstavce později zůstane hranatá). Podstavec a nápis zůstávají hladké jako dnes. `parts` (figure/base/name) platí.
   Výška modelu = jako dnes. Note: `lowpoly_faces` = skutečný počet plošek figury.
3. **Barvy**: u hranatého se nenabízí textura ani vybarvení (`paint_url`/odkaz „Vybarvit model“ skrytý, Tripo textura se nežádá); automatické
   barvy `ModelPainter::auto` pro hranatý styl: figura zlatá, podstavec černý, nápis zlatý (jako na fotce) – najdi, kde `auto` bere paletu
   (config/`PaintedColors`), a přidej variantu pro `style = lowpoly`; stránka zakázky ji převezme jako dnes (nejbližší cívky).
4. **Viewer**: hranatý model s plochým stínováním – `Shown.flat`: žádné `mergeVertices`/hladké normály ani `creaseNormals`, normály po
   ploškách (`computeVertexNormals` na neindexované geometrii). `figure.ts` ho pošle podle `generation.options.style === 'lowpoly'`
   (`GenerationController::describe` → `options.style` už vrací) i po změně podstavce. Kalkulace/zakázka nic nemění (fazety > 38° jsou ploché
   i tam).
5. **Cena a tisk** jako u ostatních stylů (`StatuePrice` pásma platí). Texty cs/en/es: `pet.style.lowpoly`, `.hint`, `figure.style.*`,
   `figure.faces` („Hrubost“), nápovědy.

## B. Výška podstavce

1. Posuvník **„Výška podstavce“** v mm na stránce mazlíčka (oval/round/plaque) i busty/postavy (všechny typy kromě `none` a `cut`), ve
   stejném kroku jako podstavec; rozsah podle typu (`PedestalChanger::HEIGHTS[type] = [min, max]`, např. oval/round 4–40, plaque 10–40, bust
   classic/socle/antique podle jejich proporcí – odvoď z dnešních výpočtů, ať dnešní hodnota padne doprostřed), **výchozí = dnešní vypočtená
   hodnota** (`0`/prázdné = auto; stránka ukáže auto hodnotu z `petState`/`state` → `pedestal_height` v note po první generaci, do té doby
   odhad z `target_mm`). Pole `pedestal_h` v `store` (generace) i v `files/{uuid}/pedestal` (změna bez generace: `PedestalChanger::change/
   changePet` → extras `ped_h`), uložené v `description` a `tool_params`.
2. Python: `mesh_tool.main` a `pet_kind.stand` berou `extras["ped_h"]` místo vypočtené výšky (plaque: text se škáluje s výškou – velikost
   písma tak, aby se jméno i věnování vešly na čelo: `_text`/plaque cap podle `ped_h`, řádky nepřesahují šířku čela, min. čitelnost 3 mm cap);
   socle/antique/classic drží proporce (šířka podle figury, výška z posuvníku).
3. **Výška modelu** = výška figury jako dnes, podstavec je navíc: řekni to u posuvníku („Výška modelu je výška figury, podstavec se přičítá.“) a
   stavový řádek/rozměry to ukážou (bbox roste).
4. Testy: po změně výšky se bbox.z modelu zvětší o rozdíl (±0,5 mm), plaque s dlouhým věnováním a malou výškou má menší písmo a text se
   vejde (bez přesahu čela – ověř z note nebo bboxu textu), `petState`/`state` vrací `pedestal_h` a auto hodnotu; stránky cs/en/es.
5. **Stabilita půdorysu** (Roman u medvěda na zadních, 150 mm, plaketa jen pod tlapkami ~70 × 30 mm: „podstavec je moc malý, podle mě
   přepadne“; dnes = otisk tlapek + 2,5 mm): spočítej **těžiště figury** (objemové, z uzavřené sítě: `mesh.center_mass`) a jeho průmět na
   podložku; půdorys podstavce musí průmět těžiště pokrýt s rezervou **≥ 15 % výšky modelu (min. 12 mm) na každou stranu** a zároveň mít
   **kratší stranu ≥ 35 % výšky modelu** (150 mm → ≥ 52 mm); u nakloněné figury (těžiště mimo otisk tlapek) podstavec protáhni tím směrem
   (obdélník/ovál se posune/roztáhne k těžišti, ne jen symetricky). Platí pro **všechny** typy: oval/round/plaque mazlíčka i sokl/classic/
   antique/round/square/column busty a postavy (socle/antique: šířka podle pravidla, proporce profilu zachovat). Výšku modelu nezvětšuj
   (výška = figura). Do note `base_grown_for_stability: true/false` + výsledný půdorys; stránka u podstavce řekne „Podstavec je větší kvůli
   stabilitě.“ (cs/en/es), když pravidlo půdorys zvětšilo. Testy: vzpřímená figura (válec 150 mm na malých tlapkách) dostane podstavec
   ≥ 52 mm pokrývající těžiště; nakloněná (těžiště mimo otisk) podstavec protažený tím směrem; ležící pes (nízký, široký otisk) zůstane
   s malým podstavcem jako dnes (`base_grown_for_stability` false). Vzorek medvěda (část C) už s tímto pravidlem.

## C. Vzorek pro Romana (zkušební tisk jen na jeho slovo)

Z existující figury v testech/fixtures (pes nebo medvěd; hledej v `tests/fixtures`, `storage`, nebo vyrob z dostupného STL) udělej hranatý
model (~1200 plošek) na černém `plaque` podstavci s nápisem „Hráč sezóny“ / věnování „U20“ normalizérem (bez generátoru), ulož
`C:\tmp\lowpoly_sample.stl` a vykresli `C:\tmp\lowpoly_sample.png` (offscreen: pyrender/trimesh, jinak matplotlib trisurf s plochým stínováním,
figura zlatá, podstavec černý, nápis zlatý). Napiš do hlášení cestu a počet plošek. Jakmile vzorek existuje, pošli jednu řádku zprávou na `main`.

## D. Testy, docs, hlášení

- `PetFigurineTest`: styl lowpoly → model s počtem trojúhelníků figury v rozsahu `faces` ±30 % (z note `lowpoly_faces` i ze souboru), vodotěsný
  bez chyb sítě (`MeshRepair::check`), podstavec hladký (plošek podstavce víc než figury není třeba testovat; stačí watertight), auto barvy
  zlatá/černá/zlatá, textura/paint nenabídnuty; `FigureToolTest`/`BustStylesTest`: styl lowpoly u busty a postavy; výška podstavce testy B.4;
  stránky cs/en/es s dlaždicí stylu a posuvníkem. Sady spouštěj po souborech: PetFigurineTest, FigureToolTest, BustStylesTest,
  BustCutControlsTest, StatuePricePageTest, ToolPageTest, HomeCreateDirectTest, GenerationTest; `npx tsc --noEmit`, `npm run build`, pint na
  vlastních souborech.
- Docs: `docs/X.md` nový § „Hranatý styl a výška podstavce“ (mazlíček), `docs/AF.md` krátký § (busta/postava): co se děje, limity, note klíče.
- Hlášení na konci: hashe commitů, testy (počty, co neprošlo a proč), odchylky, otázky pro Romana, cesta vzorku a snímku.
