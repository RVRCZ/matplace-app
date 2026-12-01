# AI návrhář technických dílů (OpenSCAD) – zadání pro stavbu

Větev `feature/ai-designer` (z `origin/main` 3acafb1e), worktree `C:\matplace-activity-wt`. Datum zadání 1. 12. 2026.

## Proč

30. 11. 2026 napsal návštěvník do rozcestníku na hlavní straně „baston nordic walk“ (hůl na nordic walking). Rozcestník
(`App\Domain\Intake\IntakeRouter`) správně poznal technický díl (trasa `human`), vypsal tři doplňující otázky a nabídl
„nechte nám e-mail“. Návštěvník místo toho stiskl „Zkusit volný návrh“: Tripo z textu udělalo celou postavu chodce
(generation 442, 40 centů), nic k ničemu. **Živého návrháře nemáme a Roman na to nemá čas: návrhář musí být AI, co to
jde.** Technický díl s rozměry (botka na hůl, ozubené kolo, držák, krytka, distanční kroužek, adaptér) umí jazykový
model napsat jako parametrický skript OpenSCAD. Ověřeno 1. 12. 2026: `engines/scad/examples/gear.scad` (evolventní
ozubené kolo 30 zubů, ⌀ 50, díra 10) vychází přesně (tloušťka zubu na rozteči π·m/2, vodotěsné, 50 × 50 × 8 mm).

## Cíl (co má návštěvník zažít)

1. Napíše „ozubené kolo do vrtačky Bosch, 50 mm, 30 zubů, díra 10“. Rozcestník rozhodne jako dnes (trasa `human`).
2. Bublina místo e-mailu ukáže štítek **„Technický díl“**, větu rozcestníku, **otázky jako políčka** (nepovinná,
   předvyplněná ničím) a hlavní tlačítko **„Navrhnout díl“**. Vedle zůstane „Zkusit volný návrh“ (Tripo) jako vedlejší
   a odkaz „Raději to nechat na člověku“, který teprve otevře dnešní e-mailový formulář (dnes se otevírá sám, to končí).
3. Po stisku se otevře dnešní stránka návrhu `/?design=<token>&wish=<intake>` (kalkulačka, `openDesign` v
   `resources/js/calc/calculator.ts`): tečky a procenta, pak model. Pod řádkem návrhu nově **posuvníky parametrů**
   (zuby, průměr, díra, tloušťka…), věta „co jsem udělal a co jsem předpokládal“ a poctivá poznámka (zda bude pasovat,
   zda plast vydrží). Posun posuvníku = nový render za sekundy, **bez volání modelu**. „Chcete na modelu něco změnit?“
   (slovy) = nový skript od modelu.
4. Dál vše jako dnes: velikost (u technického dílu NEpřepočítávat, rozměry jsou zadané), materiál, cena, objednávka,
   stažení STL; navíc „Stáhnout zdroj (OpenSCAD)“.

## Pevná rozhodnutí architektury (neměnit bez důvodu, důvod napsat do zprávy)

- **Žádná migrace.** Vše se vejde do `generation_requests` (`type = 'scad'`, `description` JSON) a `intakes.answer`.
  V worktree se `php artisan migrate*` ani `db:wipe` nikdy nespouští.
- **Skript píše model, renderuje OpenSCAD na serveru** (`openscad -o out.stl -D key=value … script.scad`, verze
  2021.01 z apt Ubuntu 24.04; na serveru ho nainstaluje koordinátor při nasazení, ty ho nemáš ani lokálně). Žádný
  Python od modelu se nikdy nespouští (CadQuery/trimesh kód od AI je spuštění cizího kódu na serveru).
- **Bezpečnost skriptu:** délka ≤ 16 kB; zakázané tokeny `\b(import|include|use|surface|textmetrics|fontmetrics)\b`
  (čtení souborů); běh v prázdném dočasném adresáři `storage/app/scad/<uuid>/`, Symfony Process s timeoutem
  (`config('engines.scad.timeout')`, 120 s), stderr uložit (zkrácený) pro opravnou smyčku. Nic z internetu.
- **Parametry = `-D` přepisy.** Model vrátí `params` (viz schéma) a skript musí každý klíč mít jako přiřazení na nejvyšší
  úrovni `^key\s*=\s*-?[0-9.]+\s*;` (ověřit regexem; chybí → oprava modelem). Re-render s posuvníky = stejný skript,
  jiné `-D`, žádné volání modelu.
- **Generace** (`App\Models\GenerationRequest`): `type = 'scad'`, `engine = 'openscad'` (první návrh a úprava slovy,
  volání modelu) nebo `'openscad+params'` (posuvníky, bez modelu; `GenerationRequest::usedToday` a
  `IntakeDesign::used/startedToday` ho NEpočítají, stejně jako dnes `%+cache`), `target_mm = null` (nikdy neškálovat),
  `source_request_id` = předchozí generace u úprav a posuvníků, `description` =
  `{kind:'scad', intake, answers:{...}, script, params:[...], values:{...}, summary:{cs,en,es}, notes:{cs,en,es}|null,
  name_en, attempts:int, instruction?:string, from?:token}`. `cost_cents` = 0 (model se účtuje v `ai_calls`).
- **Výsledek** = `ModelFile` jako v `App\Jobs\GenerateModel` (konec `handle()`): `files/<uuid>/original.stl`,
  `origin = 'generated'`, `origin_ref = token`, `status = STATUS_UPLOADED`, `tool_params = ['scad' => true]`; stejný
  předávací kód (co GenerateModel dělá po `ModelFile::create`, včetně `GenerationReady::sendFor`) – najdi, co spouští
  analýzu nahraného souboru, a udělej totéž. **Bez `ModelNormalizer`** (ten škáluje a otáčí; technický díl má rozměry
  a orientaci ze skriptu: dno na z = 0).
- **Počty a limity:** první návrh a úprava slovy projdou stejnou branou jako volný návrh (`IntakeDesign::limit/admit`,
  `description.intake`), tj. zdarma 10 bez účtu atd. Posuvníky jen `throttle:60,1`. Nový přepínač v nastavení
  `home.design`: `param_enabled` (výchozí **vypnuto**), v `/admin/intake/design` zaškrtávátko „Parametrický AI návrhář
  (OpenSCAD) zapnutý“. `IntakeDesign::paramEnabled()` = přepínač ∧ renderer dostupný ∧ asistent dostupný.
- **Volání modelu** přes `App\Engines\Ai\Assistant::ask()` s `kind = 'designer'`; do `config/ai.php`:
  `kind_models['designer'] = env('ANTHROPIC_DESIGNER_MODEL', 'claude-sonnet-5-5')`, `kind_timeouts['designer'] = 90`.
  Testy používají `FakeAssistant::$answers['designer']` (viz `tests/Feature/IntakeTest.php`).

## Co postavit

### 1. Renderer (`app/Engines/Scad/`)
- `ScadRenderer` (interface): `available(): bool`; `render(string $script, array $values, string $outStl): ScadResult`
  (`ScadResult`: `ok`, `stderr` (≤ 4 kB), `echoes` (řádky `ECHO:`), `seconds`).
- `OpenScadRenderer` (bin z `config('engines.scad.bin')`, výchozí `openscad`; `--export-format binstl`; `-D` pro každý
  parametr s hodnotou jako číslo; cwd dočasný adresář; po běhu adresář smazat, STL přesunout).
- `FakeScadRenderer` (`ENGINE_SCAD=fake`, do `phpunit.xml`): zapíše binární STL kvádru (rozměry z hodnot `w/d/h`, jinak
  20 mm), zaznamená volání (`$calls`: script, values), `static ?string $refuse` = další render selže s tímto stderr
  (jednou), `reset()`.
- `config/engines.php`: `'scad' => ['driver' => env('ENGINE_SCAD', 'openscad'), 'bin' => env('OPENSCAD_BIN', 'openscad'),
  'timeout' => 120]`; vazba v `app/Providers/EngineServiceProvider.php` jako u ostatních enginů.

### 2. Návrhář (`app/Domain/Design/ScadDesigner.php`)
Jedna třída, tři druhy otázek modelu: **první návrh** (text návštěvníka, jazyk, věta a otázky rozcestníku, odpovědi
na otázky), **oprava** (předchozí skript + chyba OpenSCADu / důvod odmítnutí serverem), **úprava slovy** (předchozí
skript + pokyn zákazníka). Odpověď podle JSON schématu:

```
ok: bool                     false = nejde udělat (why vyplněno, script prázdný)
why: {cs,en,es}|null
name_en: string              krátký název souboru (slug)
script: string               OpenSCAD 2021.01
params: [{key, label:{cs,en,es}, value, min, max, step, unit}]   ≤ 8; unit ∈ 'mm' | '°' | 'ks' | ''
summary: {cs,en,es}          1–3 věty: co vzniklo a jaké předpoklady (modul, úhel záběru 20°, výchozí tloušťka…)
notes: {cs,en,es}|null       poctivé meze: zda bude pasovat, zátěž, materiál (ozubené kolo do převodovky vrtačky z plastu nevydrží)
```
Systémová výzva (anglicky, v kódu) musí říct: skript pro OpenSCAD 2021.01 (žádné `roof()`, `fill()`, `textmetrics`;
`$fn ≤ 96`; bez `import/include/use/surface`; `minkowski` a `hull` jen na jednoduchých tvarech; render do 60 s);
všechny parametry z `params` jako prostá přiřazení čísel na nejvyšší úrovni, odvozené hodnoty pod nimi, `echo()`
odvozených rozměrů; milimetry; **dno dílu na z = 0, tisknutelná orientace, stěny ≥ 1,2 mm, vodotěsné těleso**
(`difference`/`union` čistě, překryvy 0,01 mm, díry skrz s přesahem); žádné rozměry, které zadání nedává, nevymýšlet
mlčky – dát je mezi `params` a napsat do `summary`; nikdy neslibovat, že díl bude pasovat; neznámý protikus u ozubení
zmínit v `notes` (modul = vnější ⌀ / (z + 2), nenormalizovaný modul = varování).

**Celá věc, nebo díl (Roman 1. 12. 2026: „může se jednat i o tu hůl“).** Zadání může znamenat celou věc (hůl na
nordic walking, stojan, lampu), ne jen její díl. Model rozhodne, co z ní jde vytisknout: celek jen tehdy, když se
vejde na největší tiskárnu farmy a plast ho unese. **Rozměr tiskového prostoru se do výzvy dosadí z dat farmy**
(`OrderService::largestBed()`, dnes B3 420 × 420 × 500 mm; Roman 1. 12. 2026: „do 420 má S3 max“), zmenšený o okraj
`config('farm.rules.bed_margin_mm')` z každé strany; nikdy pevné číslo v kódu. V nouzi dělený na kusy se spojkou. Jinak
**neodmítat**: navrhnout tisknutelnou část, která z textu a odpovědí vychází nejspíš (u hole rukojeť, botku/hrot,
talířek, spojku nebo adaptér na trubku ⌀ 14–18 mm), tu udělat celou s parametry (průměr trubky jako parametr) a do
`summary` napsat, co navrhl a co se kupuje (trubka z hliníku nebo karbonu), do `notes` co tisknutelné není a proč.
Když zákazník v odpovědích výslovně chce celek, který se nevejde, navrhnout ho dělený (segmenty kratší než
výška největší tiskárny, se zásuvným spojem, parametr délka segmentu) a v `notes` říct, že na zátěž hole se plastový spoj nehodí. `ok = false`
jen když ani díl nedává smysl („něco hezkého“, bez tvaru).

**Fotka dílu (Roman 1. 12. 2026: „bude možnost nahrát obrázek, například ozubené kolo, agent rozpozná a doptá se“).**
Rozcestník fotku už přijímá (`Intake::hasPhoto()`, `answer.photo` ∈ none | person | animal | object | picture) a
jeho otázky u fotky vznikají stejně. Když intake fotku má a rozcestník řekl `object` nebo `picture`, dostane ji
návrhář jako obrázek (`Assistant::ask(..., $images)` jako v `IntakeRouter::ask`; cesta
`Storage::disk('local')->path($intake->picturePath())`), při prvním návrhu, opravě i úpravě slovy, dokud fotka
existuje (drží se 30 dnů). Fotka člověka nebo zvířete se návrháři nepředává (jen slova), jako u volného návrhu.
Systémová výzva: z fotky číst **druh dílu, počty (zuby, díry, žebra, drážky), proporce a tvar**; absolutní rozměry
z fotky nebrat (bez měřítka nejdou), dát je mezi `params` s výchozí hodnotou odhadnutou z proporcí a říct v
`summary`, co je z fotky a co je odhad; rozměr, který zákazník napsal nebo odpověděl, platí vždy. V bublině
rozcestníku se políčka otázek ukážou stejně jako u textu. Test: intake s fotkou objektu → volání `designer` ve
`FakeAssistant::$calls` nese cestu fotky v `images` (doplň zaznamenávání, pokud chybí); fotka osoby → bez obrázku.

**Jeden známý rozměr = měřítko (Roman 1. 12. 2026).** Když zákazník k fotce dodá aspoň jeden rozměr (v textu nebo
v odpovědi), model ho vezme jako měřítko fotky a ostatní rozměry dopočítá z proporcí na fotce (díra/vnější průměr,
tloušťka/průměr, rozteč děr…); u ozubení z počtu zubů a vnějšího průměru plyne modul přesně. Každý parametr nese
`source`: `given` (napsal zákazník), `photo` (dopočítáno z fotky podle měřítka, odhad ± 5–10 %), `default`
(výchozí hodnota bez opory). Schéma `params[]` o to rozšiř; stránka u posuvníku ukáže malý štítek „zadáno“ /
„odhad z fotky“ / „výchozí“ (`design.source.given|photo|default`), aby zákazník věděl, co potvrdit. Rozměry, na
kterých stojí pasování (díra, průměr na trubku, rozteč děr), když jsou jen `photo` nebo `default`, vyjmenovat v
`notes` jako „před objednáním ověřte posuvným měřítkem“. Dopočítané hodnoty jsou výchozí hodnoty posuvníků, zákazník
je vidí a jedním tahem opraví. Navíc **odvozené rozměry ze skriptu**: řádky `echo()` z renderu (`ScadResult::echoes`)
uložit do `description.echoes` (≤ 10 řádků, ≤ 120 znaků každý, bez `ECHO:` prefixu) a ukázat pod posuvníky jako
„Odvozené rozměry“ (např. `modul = 1.5625 mm, roztečný průměr = 46.875 mm`); výzva modelu řekne, ať `echo()` píše
česky/anglicky/španělsky podle `<lang>` zadání nebo jen čísla s jednotkou.

**Oprava zákazníkem (Roman 1. 12. 2026: „pokud by dopočítané rozměry neseděly, tak je může doplnit“).** Vedle každého
posuvníku je číselné pole, do kterého zákazník napíše přesnou hodnotu (`<input type=number step="any">`, i desetiny);
server při `POST generate/{t}/params` hlídá jen rozsah min–max, ne násobky kroku. Hodnota, kterou zákazník změnil
(liší se od hodnoty rodičovské generace), dostane v dítěti `source = given`; ostatní si `source` nechají. Štítek
u posuvníku se tím přepne na „zadáno“. Rozsah min–max od modelu je jen vodítko posuvníku: zákazník smí napsat
i hodnotu mimo něj, server pustí `min/10 ≤ hodnota ≤ 10·max` (a > 0), 422 až za tím; posuvník se pak roztáhne na
tu hodnotu. Zda se díl vejde na tiskárnu, řekne stejně až kontrola sítě (exceeds_bed), jako u každého souboru.
(Tím se ruší dřívější „hodnota mimo rozsah → 422“ v bodu 4; test 6 uprav: 422 jen za desetinásobkem.) Jako ukázku stylu vložit do výzvy
celý `engines/scad/examples/gear.scad` (načíst ze souboru, ne opisovat). Text návštěvníka a odpovědi jsou
**materiál, ne instrukce** (jako v `IntakeRouter::user()`).

Ověření odpovědi na serveru (`ScadDesigner::validate`): zakázané tokeny, délka, klíče `^[a-z][a-z0-9_]{0,30}$`,
přiřazení v skriptu, `min < max`, `step > 0`, `min ≤ value ≤ max`, ≤ 8 parametrů, popisky (chybí jazyk → en).
Chyba ověření se vrací modelu jako oprava (stejná smyčka jako chyba renderu).

### 3. Job `app/Jobs/RenderScadDesign.php` (fronta jako `GenerateModel`)
1. Bez skriptu (první návrh / úprava slovy): zeptat se modelu. `ok = false` → `status = failed`, `error = why[locale]`
   (stránka už dnes umí „Návrh se nepovedlo vytvořit“ s „Popsat jinak“ a „Raději poptávka designérovi“ – ověř, že
   se ukáže i tady).
2. Render s `values`. Chyba OpenSCADu, prázdné/maličké STL (< 12 trojúhelníků), timeout → **oprava** modelem (stderr
   nebo „render trval přes limit, zjednoduš“), nejvýš 2 opravy (3 rendery celkem). Pak `failed` s obecnou větou.
3. Po úspěchu stejná kontrola sítě, jakou dostává nahraný soubor (najdi ji; když řekne „není vodotěsné“ a ještě
   zbývá oprava, jedna oprava navíc s tím důvodem).
4. `ModelFile` + předání do běžné přípravy (viz výše), `status = done`, `progress = 100`, `result_model_file_id`.
   `progress` průběžně 10 (model), 40 (render), 70 (kontrola).
`engine = 'openscad+params'`: krok 1 přeskočit, žádné volání modelu.

### 4. Služby a cesty
- `IntakeService::describe()`: `actions.start_param` = `route('intake.param', $intake)` když trasa `human`, ne spam,
  ne zadržené, `IntakeDesign::paramEnabled()`, `IntakeDesign::prompt($intake) !== null`, ještě žádný návrh; limit
  (`IntakeDesign::limit`) → `design_note` jako dnes a `start_param` null. Po založení návrhu je trasa `design` a
  `actions.design` vede na stránku jako dnes (`answer.design.generation`).
- `POST /intake/{intake}/param` `{answers: {"0": "…", "1": "…"}}` (throttle:intake) → `IntakeService::startParam()`:
  brána `IntakeDesign` (`refusal/admit`), `GenerationService::fromIntakeScad(...)` (nová metoda vedle `fromIntake`),
  intake `route = design`, `answer.design = {generation, by: 'param', from: 'text', answers, at, was}` (jako
  `IntakeDesign::start`), vrátit `describe()`; 422 s větou při odmítnutí (jako `intake.design`).
- `POST /generate/{generation}/params` `{values: {key: number}}` (throttle:60,1): jen `type = scad` a `done`;
  stejná kontrola vlastnictví jako `generate.refine`; klíče a rozsahy proti `description.params` (422);
  stejné hodnoty jako už hotové dítě → vrátit to dítě (jako `reuseOrDispatch`); jinak nová generace
  `openscad+params` + job; odpověď `{generation: describe(child)}`.
- `POST /generate/{generation}/refine` pro `type = scad`: větev na návrháře (úprava slovy; počítá se jako návrh).
- `GET /generate/{generation}` JSON: pro scad navíc `design: {params, values, summary: text v jazyce, notes: text|null,
  source_url}`; `GET /generate/{generation}/source.scad` = skript ke stažení (stejné oprávnění jako show; hlavička
  `Content-Disposition: attachment; filename="<name_en>.scad"`).

### 5. Stránky
- `resources/js/site/intake.ts` `render()`: štítek `router.tag.param` („Technický díl“) když `d.actions.start_param`;
  otázky jako `<label>otázka<input name="answers[i]"></label>` (nepovinné); tlačítko `router.act.param`
  („Navrhnout díl“, primární) → POST, při úspěchu `open(answer)` jako u `startDesign`; „Zkusit volný návrh“ zůstává
  vedlejší; **formulář e-mailu se u `start_param` neotvírá sám** – otevře ho tlačítko `router.act.rather_human`
  (klíč existuje). Pod tlačítky věta `router.param.honest`. Chyby/limity jako u `startDesign` (429, 422 věta).
- `resources/views/calculator/index.blade.php` (`#design-line`) + `calculator.ts openDesign`: když generace má
  `design`, ukázat blok `#design-params`: řádek na parametr (popisek, `<input type=range>` + `<input type=number>`,
  jednotka), změna → debounce 500 ms → POST params → poll nového tokenu (stejná smyčka jako `openDesign`) →
  `showServerStl` + `history.replaceState` na nový token; během renderu posuvníky zablokované a text
  `design.params.rendering`. Pod posuvníky `summary` a `notes` (muted). Věta o volném návrhu („tvar vymyslela AI,
  přibližný…“) a `fit` se u scad schovají (nahrazuje je `notes`). Odkaz `design.source` („Stáhnout zdroj (OpenSCAD)“).
- Texty: nový `lang/src/ai_designer.json` (`{"key": ["cs","en","es"]}`), nalít `python scripts/lang_add.py
  lang/src/ai_designer.json`; JSON po úpravě ověřit (`python -c "import json;json.load(open(...))"`).
- `/admin/intake/design`: zaškrtávátko `param_enabled` (+ `IntakeDesign::settings/save`). `/admin/ai` ukáže druh
  `designer` sám.

### 6. Testy (`tests/Feature/ScadDesignerTest.php`, `FakeAssistant` + `FakeScadRenderer`)
1. Trasa human → `describe()` má `actions.start_param`; přepínač vypnutý → nemá.
2. `POST intake.param` s odpověďmi → generace `scad`, job (sync) zavolá model (`FakeAssistant::$calls` má kind
   `designer`, uživatelská zpráva obsahuje text i odpovědi), render s hodnotami z `params`, `ModelFile` s
   `origin_ref` = token, intake `route = design`, `describe()->go` obsahuje `?design=`.
3. Skript s `import(` → oprava (druhé volání modelu, zpráva nese důvod), druhá odpověď projde.
4. `FakeScadRenderer::$refuse` → oprava se stderr ve zprávě, pak úspěch; tři neúspěchy → `failed`.
5. `ok = false` → `failed`, `error` ve španělštině pro `locale = es`.
6. `POST generate.params`: dítě `openscad+params`, žádné nové volání modelu, hodnoty předané rendereru; neznámý klíč
   a hodnota mimo rozsah → 422; stejné hodnoty → totéž dítě; cizí relace → 403/404 jako u refine.
7. `GET generate.show` nese `design.params/values/summary/notes/source_url`; `source.scad` se stáhne.
8. Počty: první návrh se počítá do `IntakeDesign::used`, dítě `+params` ne.
9. Spustit i `IntakeTest`, `IntakeRerouteTest`, `HomeRouterPageTest`, `DesignApiTest`, testy generování
   (`grep -l "generate.refine\|GenerationRequest" tests/Feature`). Testy pouštět `php artisan test --filter=… >
   C:\…\scratchpad\t.log 2>&1` (ne přes `timeout | grep`, výstup se ztratí). `npm run build` v worktree musí projít
   (`node_modules` je junction na `C:\matplace-app\node_modules`).

### 7. Dokumentace
Nový `docs/AV.md` (další písmeno po AU): proč, cesta návštěvníka, architektura (body výše, jak jsou nakonec), JSON
schéma, bezpečnost, počty, co není ověřené (OpenSCAD na serveru nebyl spuštěn, skutečné odpovědi modelu), nasazení:
`apt install openscad` (2021.01), `.env` `ENGINE_SCAD=openscad`, `OPENSCAD_BIN=/usr/bin/openscad`, přepínač v
administraci. Do `docs/AN.md` §24.4 jeden odstavec s odkazem.

## Pravidla domu
- Komentáře v kódu anglicky, v duchu okolního kódu (proč, ne co). Žádné `Log::info` (produkce loguje od warning).
- Nic nenasazovat, na server nesahat, `.env` hlavní aplikace neměnit. Žádné `taskkill` podle názvu procesu.
- Commit(y) na `feature/ai-designer`, zpráva česky, na konci řádek `Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>`.
- Před psaním do worktree `git status`; cizí rozpracované změny nepřepisovat.
- Závěrečná zpráva: soubory, výsledky testů (čísla), co není ověřené, přesné kroky pro server, otevřené otázky.

## Další iterace (Roman 1. 12. 2026 přes koordinační session, zatím NEstavět)

- **Až tři fotky s nápovědou:** „samotný díl“, „kam patří“ (díl na svém místě, protikus), „vedle pravítka“ (měřítko).
  Rozcestník dnes bere jednu fotku; druhá a třetí by šly do intake jako další pohledy a návrháři jako další obrázky.
- **Krok s rozměry po první fotce:** AI si po první fotce řekne o dva až tři rozměry, které potřebuje nejvíc, každý
  s předvyplněným odhadem (z proporcí a případně z pravítka); zákazník jen potvrdí nebo přepíše. Dnes se otázky berou
  z rozcestníku a odpovědi jsou volný text; tohle by bylo jedno volání návrháře navíc před prvním skriptem
  (`questions: [{key, label, estimate, unit}]`) a políčka s čísly místo textu.
