# AV. AI návrhář technických dílů (OpenSCAD)

Větev `feature/ai-designer`, 1. 12. 2026. Zadání: `docs/prompts/ai-navrhar.md`. Navazuje na volný návrh (`docs/AN.md` §24.4).

## 1. Proč

30. 11. 2026 napsal návštěvník „baston nordic walk“. Rozcestník správně poznal technický díl (trasa `human`) a nabídl
e-mail; návštěvník místo toho zkusil volný návrh a Tripo z toho udělalo postavu chodce (generation 442, 40 centů).
Živého návrháře nemáme, takže ho dělá AI: technický díl s rozměry umí jazykový model napsat jako parametrický skript
OpenSCAD, server ho vykreslí a návštěvník ho dolaďuje posuvníky. Ověřeno 1. 12. 2026 na `engines/scad/examples/gear.scad`
(evolventní kolo 30 zubů, ⌀ 50, díra 10: tloušťka zubu na rozteči π·m/2, vodotěsné, 50 × 50 × 8 mm).

## 2. Cesta návštěvníka

1. Napíše „ozubené kolo do vrtačky Bosch, 50 mm, 30 zubů, díra 10“. Rozcestník rozhodne jako dosud (`human`).
2. Bublina ukáže štítek „Technický díl“, větu rozcestníku, **otázky jako nepovinná políčka** a tlačítko „Navrhnout díl“.
   Vedle je „Zkusit volný návrh“ (když je zapnutý) a „Raději poptávka designérovi“, které teprve otevře e-mailový formulář.
3. Po stisku se otevře stránka návrhu `/?design=<token>&wish=<intake>`: tečky a procenta, pak model. Pod řádkem návrhu
   **posuvníky parametrů**, věta „co jsem udělal a co jsem předpokládal“ (`summary`), poctivé meze (`notes`) a odkaz
   „Stáhnout zdroj (OpenSCAD)“. Posun posuvníku = nový render za sekundy bez volání modelu. „Chcete na modelu něco změnit?“
   (slovy) = nový skript od modelu.
4. Dál vše jako dosud: velikost (u dílu se nepřepočítává, rozměry jsou zadané), materiál, cena, objednávka, STL.

## 3. Architektura (jak je to nakonec)

- **Žádná migrace.** Vše v `generation_requests` (`type = 'scad'`, `description` JSON) a `intakes.answer`.
- **Renderer** `app/Engines/Scad/`: `ScadRenderer` (rozhraní), `OpenScadRenderer` (`openscad -o out.stl --export-format binstl
  -D k=v script.scad` v prázdném adresáři `storage/app/scad/<uuid>/`, `Process` s timeoutem, adresář se po běhu maže),
  `FakeScadRenderer` (kvádr z hodnot `w/d/h`, `$calls`, `$refuse`; `ENGINE_SCAD=fake` v `phpunit.xml`). `config/engines.php` `scad`.
- **Návrhář** `app/Domain/Design/ScadDesigner.php`: tři druhy otázek modelu (první návrh, oprava, úprava slovy) přes
  `Assistant::ask()` s `kind = 'designer'` (`config/ai.php`: model `ANTHROPIC_DESIGNER_MODEL`, výchozí `claude-sonnet-5-5`,
  timeout 90 s). Systémová výzva je anglicky v kódu a obsahuje celý `engines/scad/examples/gear.scad`. Slova a odpovědi
  návštěvníka jsou materiál ve značkách, ne instrukce.
- **Celá věc, nebo díl** (Roman 1. 12. 2026: „může se jednat i o tu hůl“). Model rozhodne, co z věci jde vytisknout.
  Celek jen když se vejde na **největší tiskárnu farmy**: rozměr se do výzvy dosazuje za běhu z
  `OrderService::largestBed()` zmenšený o dvojnásobek okraje (`FarmSettings` `bed_margin_mm`, výchozí `config('farm.settings.bed_margin_mm')`,
  stejně jako `ModelValidator::judge`); dnes B3 420 × 420 × 500 → 416 × 416 × 496 mm. Žádné pevné číslo v kódu; bez jediné
  tiskárny nouzově 200 mm (`ScadDesigner::usableBed`). Jinak model **neodmítá**, ale navrhne tisknutelnou část (u hole
  rukojeť, botku, talířek, spojku/adaptér na trubku ⌀ 14–18 mm s průměrem trubky jako parametrem), do `summary` napíše, co
  se kupuje (trubka), do `notes`, co se tisknout nedá a proč. Když zákazník výslovně chce celek, který se nevejde, dostane
  ho dělený (segmenty kratší než výška té tiskárny, zásuvný spoj, délka segmentu jako parametr) a v `notes` stojí, že
  plastový spoj na zátěž hole nestačí. `ok = false` jen když ani díl nedává smysl. Chování výzvy testy nepokrývají
  (jen to, že pravidlo a rozměry z tiskárny ve výzvě jsou).
- **Fotka dílu.** Když intake má fotku a rozcestník řekl `answer.photo` = `object` nebo `picture`, dostane ji návrhář jako obrázek
  (`IntakeDesign::paramPhotoPath`, cesta jako v `IntakeRouter::ask`) při prvním návrhu, opravě i úpravě slovy, dokud soubor existuje
  (30 dnů). Fotka člověka nebo zvířete se nepředává. Fotka samotná (bez slov) stačí, aby se tlačítko „Navrhnout díl“ nabídlo.
  Výzva: z fotky číst druh dílu, počty, proporce, tvar; absolutní rozměry z fotky nebrat.
- **Jeden známý rozměr = měřítko.** Každý parametr nese `source` ∈ `given` | `photo` | `default` (chybí nebo nesmysl → `default`). Rozměr
  od zákazníka je měřítko fotky, ostatní se dopočítají z proporcí (`photo`, odhad ± 5–10 %); rozměry, na kterých stojí pasování a jsou jen
  `photo`/`default`, výzva vyjmenuje v `notes` jako „před objednáním ověřte posuvným měřítkem“. Stránka ukáže u posuvníku štítek
  (`design.source.given|photo|default`).
- **Odvozené rozměry.** Řádky `echo()` z renderu jdou do `description.echoes` (bez `ECHO:`, ≤ 10 řádků × 120 znaků,
  `RenderScadDesign::echoes`), `GET generate/{t}` je vrací v `design.echoes` a stránka je ukáže pod posuvníky („Odvozené rozměry“).
- **Oprava zákazníkem.** Vedle posuvníku je číselné pole (`step="any"`, desetiny). Rozsah min–max od modelu je jen vodítko posuvníku:
  server pustí `min/10 ≤ hodnota ≤ 10·max` (u kladného rozsahu i > 0), 422 až za tím; posuvník se na hodnotu roztáhne. Hodnota změněná
  oproti rodiči dostane v dítěti `source = given` (a jeho `value`/`min`/`max` se upraví), ostatní si `source` nechají. Zda se díl vejde
  na tiskárnu, řekne až kontrola souboru jako u každého.
- **Ověření odpovědi** (`ScadDesigner::validate`): délka ≤ 16 kB, zakázaná slova `import|include|use|surface|textmetrics|fontmetrics`
  (i v komentáři, schválně přísně), klíče `^[a-z][a-z0-9_]{0,30}$`, každý klíč je v skriptu řádek `key = číslo;` od začátku
  řádku, `min < max`, `step > 0`, `min ≤ value ≤ max`, ≤ 8 parametrů, chybějící jazyk se doplní angličtinou. Chyba se vrací
  modelu jako oprava.
- **Job** `app/Jobs/RenderScadDesign.php` (výchozí fronta): model (progress 10) → render (40) → kontrola sítě `MeshRepair::check` (70)
  → `ModelFile` (`origin = generated`, `origin_ref = token`, `tool_params = ['scad' => true]`, bez `ModelNormalizer`) →
  `GenerationReady::sendFor` + `ProcessModelFile::dispatch` (stejná příprava jako nahraný soubor). Chyba OpenSCADu, prázdné
  nebo maličké STL (< 12 trojúhelníků) a timeout = oprava modelem, nejvýš 2 opravy (3 rendery); nevodotěsná síť = jedna z těch
  oprav, když ještě nějaká zbývá. Pak `failed` s větou `ai_designer.failed`. `ok = false` → `error` = `why` v jazyce přání.
  `engine = openscad+params`: bez modelu a bez oprav.
- **Generace**: `engine = openscad` (první návrh, úprava slovy) nebo `openscad+params` (posuvníky), `target_mm = null`,
  `source_request_id` = předchozí generace, `cost_cents = 0`. `description` = `{kind, intake, answers, locale, script, params, values,
  summary, notes, name_en, attempts, instruction?, from?}` (`locale` přibyl proti zadání: job nemá požadavek, ze kterého by jazyk vzal).
- **Cesty**: `POST /intake/{intake}/param` (`{answers: {"0": "…"}}`, `throttle:intake`), `POST /api/generate/{g}/params`
  (`{values: {key: number}}`, `throttle:60,1`; 422 na neznámý klíč a hodnotu za desetinásobkem rozsahu; stejné hodnoty jako existující dítě nebo
  jako samotný díl vrátí to, co už je), `POST /api/generate/{g}/refine` pro `scad` (návrhář), `GET /api/generate/{g}` nese
  `kind: 'scad'` a `design {params, values, summary, notes, source_url}`, `GET /api/generate/{g}/source.scad` (příloha).
  Žádná kontrola vlastnictví, jako u `refine`: token je tajemství.
- **Stránky**: `intake.ts` (štítek, políčka, tlačítko, `actions.start_param`; e-mail se neotevírá sám), `calculator.ts`
  `showScadParams` (posuvník + číslo, debounce 500 ms, zámek při renderu, `history.replaceState` na nový token) a blok
  `#design-params` v `calculator/index.blade.php`; věta o volném návrhu a `fit` se u dílu schovají. Texty `lang/src/ai_designer.json`.
- **Počty**: první návrh a úprava slovy jdou branou `IntakeDesign::limit/admit` (zdarma 10 bez účtu atd., `runs()` počítá i
  `type = scad`); `openscad+params` se nepočítá (jako `%+cache`). `IntakeDesign::paramEnabled()` = přepínač `param_enabled`
  (výchozí vypnuto) ∧ renderer dostupný ∧ asistent dostupný.
- **Admin**: `/admin/intake/design` má zaškrtávátko „Parametrický AI návrhář (OpenSCAD) zapnutý“ a upozornění, že OpenSCAD chybí.
  `/admin/ai` ukáže druh `designer` sám.

## 4. JSON schéma odpovědi modelu

```
ok: bool          why: {cs,en,es}      name_en: string       script: string (OpenSCAD 2021.01)
params: [{key, label:{cs,en,es}, value, min, max, step, unit ∈ mm | ° | ks | ''}]   (≤ 8)
summary: {cs,en,es}     notes: {cs,en,es}
```
`why` a `notes` jsou objekty s prostými řetězci (prázdný = nic), ne `null`: API odmítá víc než 16 typů s `null`.

## 5. Bezpečnost

Žádný Python od modelu se nespouští. Skript je text pro OpenSCAD, který běží v prázdném dočasném adresáři s timeoutem 120 s,
bez `import/include/use/surface`; stderr se ukládá zkrácený (≤ 4 kB) jen pro opravu. Text návštěvníka je materiál ve značkách.
`-D` hodnoty jsou jen čísla ověřená proti rozsahům z `description.params`.

## 6. Co není ověřené

- OpenSCAD na serveru nebyl spuštěn (ani lokálně): příkazový řádek (`--export-format binstl`, `QT_QPA_PLATFORM`, `HOME`) je podle
  dokumentace 2021.01, ne podle zkoušky. Celý běh je zkoušený jen s `FakeScadRenderer`.
- Skutečné odpovědi modelu: kvalitu skriptů, to, jak často projde bez opravy, a cenu volání nikdo neviděl. Výzva je zkoušená jen v testech.
- Jak se model zachová u „hole“ (celek × díl × dělený) podle pravidla výše.
- Že `MeshRepair::check` na skutečné STL z OpenSCADu řekne `watertight`.
- Prohlížeč: build projde (`tsc`), posuvníky nikdo neklikal.

## 7. Nasazení

1. `apt install openscad` (Ubuntu 24.04: 2021.01), ověřit `openscad --version`.
2. `.env`: `ENGINE_SCAD=openscad`, `OPENSCAD_BIN=/usr/bin/openscad` (volitelně `ANTHROPIC_DESIGNER_MODEL`, `OPENSCAD_TIMEOUT`); `php artisan optimize`.
3. Adresář `storage/app/scad` musí být zapisovatelný pro uživatele PHP/fronty; restart workeru fronty (nový job).
4. V `/admin/intake/design` zaškrtnout „Parametrický AI návrhář (OpenSCAD) zapnutý“. Bez toho se nic nenabízí.
5. Zkouška: napsat na úvodní straně „ozubené kolo, 50 mm, 30 zubů, díra 10“, stisknout „Navrhnout díl“, pohnout posuvníkem.
