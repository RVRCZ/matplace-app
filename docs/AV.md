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


## 8. Kolo 2: stránka nástroje `/tools/part`

Zadání `docs/prompts/ai-navrhar-2.md`, rámec `docs/prompts/spolecny-vzor-peti-cest.md` (Roman, 1. 12. 2026: „Sjednotit“). Náhradní díl má
vlastní stránku se stejným tvarem a ovládáním jako busta; kolo 1 (stránka návrhu v kalkulačce, `POST intake/{t}/param`) zůstává pro odkazy,
které už existují.

### Cesta
1. **Okno v prohlížeči** (`_part_drop.blade.php`, styl a tlačítka okna busty): tři místa pro fotku s nápovědou „samotný díl“ · „kam patří“ ·
   „vedle pravítka“ (každá nepovinná; telefon „Vyfotit“, počítač „Nahrát fotku“ + drop), věta „co to je a kam to patří“, souhlas
   (`_consent_row`). Bez fotky i věty stojí pod tlačítkem šedě, co chybí (`part.block.*`).
2. **Dotaz na rozměry** po první fotce nebo větě (jedno volání, debounce): `POST /api/part/ask` → `ScadDesigner::askDimensions` (`kind =
   designer`, vlastní krátká výzva „You write no script here“) → `{ok, kind, note, questions: [{key, label, estimate, unit, min, max, step,
   source}] ≤ 3}`. Odpověď se ověří (`validateAsk`: klíče, číslo, rozsah se rozšíří, aby držel odhad; co nejde pochopit, se zahodí) a uloží do
   `intakes.answer.part_ask`. Nespadá do volných návrhů, drží ji `throttle:intake` (5 za hodinu na relaci a adresu, takže **jeden návrh = dvě
   volání**). Model nedostupný = žádná políčka, návrh jde dál. `ok = false` = rovnou cesty z bodu 6.
3. **Navrhnout díl**: `POST /api/part/design` → `IntakeDesign::startParam($intake, $answers, …, 'part')` → `GenerationService::fromIntakeScad`
   s fotkami. Odpovědi jsou `{key: číslo}` (jen klíče, na které se ptalo) a jdou do `description.answers`; do výzvy jako `<answers>` se
   řádkem `key = hodnota jednotka (štítek): potvrdil odhad / napsal vlastní číslo` (RenderScadDesign::dimensions podle `part_ask`).
   Bez tokenu vznikne intake (`kind` text, `route` tool/part, po stisku `design`), takže počty a administrace vidí totéž co u rozcestníku.
4. **Náhled a dlaždice**: `part.ts` (`bootPart`) – tečky loga, průběh, `?generation=<token>` v adrese; v panelu **Rozměry** (posuvník + číslo
   na každý parametr, štítek zdroje, „Odvozené rozměry“, `POST /api/generate/{t}/params` z kola 1; překreslení nechá řádky být, ať se nezahodí
   rozepsané číslo; tlačítko do zakázky je mezitím zamčené) a **Barva** (jedna, okno barev nástroje; `POST /api/part/{token}/color` ji zapíše
   do `tool_params.part_colors.body`, zakázka pak otevře nejbližší cívku). Velikost se u dílu nenabízí. Vše ostatní je pod sbaleným
   „Další nastavení“ (`page.blade.php` parametr `more`, materiál + počet kusů v `_print_fields.blade.php`). „Chcete něco změnit?“ slovy =
   `generate.refine` z kola 1.
5. **Cena hned**: rozpětí z odhadu v prohlížeči (`rough.ts`, ceníky farmy z `cfg.price`, rozpětí podle tvaru z `rangeFactors`, měna návštěvníka),
   „od X do Y“; na telefonu ho zrcadlí lišta dole (`x-action-bar :price`). Tlačítko je tlačítko stránky (`Stage.go` + `Stage.leave`, rovnou
   do zakázky, `NextStep::direct('part')`); jeho slovo je společné (`param.go.order`), „Objednat za X“ je připravené (`part.go.price`,
   `goLabel(binding)`), až bude závazná cena před řezem (session 5a).
6. **Když to stroj nezvládne** (model řekl `ok = false`, opravy vyčerpané, render selhal): věta v okně a dvě cesty – „Nahrát vlastní model“
   (`route('home')#hero`) a „Dejte mi vědět e-mailem“ (`POST /api/part/later`, e-mail + souhlas → `IntakeRequest.status = later`).
   Nikomu nejde e-mail, nikdo není slíben (testy hlídají i slova v textech); v administraci je řádek `Nechal e-mail: napíšeme, až to půjde`
   ve streamu aktivity a stav „napíšeme, až to půjde“ v detailu intake.

### Fotky
- Moderace jako u busty (`VisionDescriber::moderate`, nová větev `part`: stroj, ruka nebo pravítko v záběru nejsou důvod k odmítnutí),
  zamítnutá fotka = 422 `photo_rejected` s `view` (místo fotky), událost `photo_rejected` s kódem a `kind = part`; stránka označí místo.
- Fotky jdou klientem zmenšené na 2 000 px (`shrinkPhoto`) a **jen jednou**: s dotazem; k návrhu se přidají jen ty, které se změnily.
- Uložení: v adresáři intake `part_<místo>.jpg` (30 dní jako každá fotka intake, `matplace:prune`), `answer.part_photos`, `answer.photo = object`.
  Návrh dostane **vlastní kopie** v `photos/parts/` (`image_path` + `views` generace, `description.photo_roles`, `delete_photo`), které
  `RenderScadDesign` smaže po hotovém, zamítnutém i selhaném běhu (`forgetPhotos`). „Změna slovy“ pak vidí fotky z intake.
- Návrháři se říká, co která fotka je (`ScadDesigner::ROLES`); pravítko je měřítko.

### Rozcestník
- `IntakeRouter::TOOLS['part']` + `IntakeRouter::tools()`, které `part` vrací jen když je návrhář zapnutý (jinak by rozcestník poslal
  návštěvníka na stránku „nedostupné“). Systémová výzva: technický díl je `tool part`, `human` jen pro slova, která nepopisují věc.
  Klíčová slova (bez klíče) posílají technický dotaz na `part`, dokud je návrhář zapnutý, jinak k člověku jako dřív.
- `IntakeDesign::wanted` nikdy nezmění `part` s nízkou jistotou na volný tvar generátoru (rozměry by se ztratily).
- `describe()` nabízí `start_param` (kolo 1) jen pro trasu `human`; tool `part` jde běžnou cestou nástroje (`?intake=` otevře stránku:
  fotka rozcestníku do prvního místa, text do věty, token je token dotazu i návrhu – jeden záznam přání).
- Vypnutý přepínač: stránka říká „dočasně nedostupný“, API vrací 503, `/tools` ho nevypisuje.

### Co není ověřené
- Skutečné odpovědi modelu na `askDimensions` (kvalita odhadů z fotek a pravítka, kolik otázek, jak často `ok = false`) a cena toho volání.
- Posuvníky, okno s fotkami, tečky, lišta s cenou a „Vyfotit“ v prohlížeči a na telefonu: build (`tsc`, vite) projde, nikdo neklikal.
- Cena před řezem (session 5a, `feature/preslice-quote`): dnes je to rozpětí z odhadu; až bude závazná cena v main, doplní se do `priced()`
  a do `goLabel()` v `part.ts`.
- Karta nástroje `public/img/tools/part-*` je zatím kopie karty „víčko“ (testy karet chtějí tři soubory); nová fotka přes `scripts/card_images.py`.
- Celé jako dvě volání z jedné relace: `throttle:intake` pustí pět za hodinu, takže ve skutečnosti dva návrhy za hodinu.

### 8.x Cena před řezem na stránce dílu (1. 12. 2026, po nasazení `feature/preslice-quote`)

Stránka si po navržení dílu (a po každé změně kusů nebo materiálu) vyžádá `GET /api/part/{generace}/quote?copies=&material=`:
`OrderService::quoteForFile` sestaví neuloženou zakázku se stejným strojem, druhem a výchozími volbami, jaké by vzalo
`create()` (kvalita i pevnost standard, podpěry auto, jednotky podle odhadu z rozměrů), a spočítá ji přes `quoteFor` –
tedy **totéž číslo, které zakázka ukáže ve stavu `awaiting_choices`** (test `PartToolTest`: cena na stránce = `price_total`
zakázky). V korunách, stránka ji ukáže v měně návštěvníka. Pak je pod dlaždicemi jedna cena s větou „Cena je konečná…“
(`part.price.note.quote`) a tlačítko **„Objednat za X Kč“** (`part.go.price`). Když farma cenu nedá (přepínač
`farm.quote_before_slice` vypnutý, zavřená farma, žádný stroj, výpadek), zůstane rozpětí z odhadu a společné slovo tlačítka.

## 9. Hladké kružnice: rozlišení nastavuje dílna (větev `fix/scad-smooth`, 1. 12. 2026 večer)

Roman u prvního ostrého ozubeného kola (24 zubů, modul 1,5): „kolečko není úplně hladké“ – v náhledu fazety na díře i na bocích zubů.
Ve skriptech nebylo žádné `$fn`/`$fa`/`$fs`, OpenSCAD jel na výchozích `$fa = 12°`, `$fs = 2 mm` (~30 segmentů na kružnici).

- `App\Engines\Scad\ScadResolution::prepare($script)`: před každý renderovaný skript (první návrh, posuvníky, revize, oprava) jde hlavička
  `$fa = 2; $fs = 0.3;` (kružnice r 20 mm ≈ 180 segmentů; žádné pevné `$fn`, ať malé zaoblení nemá tisíce trojúhelníků) a globální příkazy
  `$fn = …;`, `$fa = …;`, `$fs = …;` skriptu (samostatný řádek, číslo) se nahradí komentářem – model nemůže rozlišení snížit. `$fn` jako argument
  (`cylinder(d = 3, $fn = 16)`) zůstává. Uložený skript (stažení `source.scad`, předloha pro revizi a opravu) je modelův beze změny; hlavičku
  dostává jen render (`RenderScadDesign::renderSmooth`).
- Čas: `OPENSCAD_TIMEOUT` 120 s zůstává; když jemný render vyprší, job to zkusí ještě jednou s `$fa = 4; $fs = 0.6;` (COARSE) a do `notes` všech
  tří jazyků připíše větu `ai_designer.coarse` („Díl je vykreslený o něco hruběji…“). Teprve druhé vypršení je oprava modelem jako dřív.
- Prompt návrháře: nenastavovat `$fn`/`$fa`/`$fs` globálně, `$fn` jako argument jen u drobné díry (< 4 mm) a nikdy pod 24, boky zubů evolventou
  s ≥ 12 body na bok (příklad `gear.scad` má 14 a už bez `$fn = 96`).
- Testy: `ScadResolutionTest` (hlavička, co se maže a co zůstává; s nainstalovaným OpenSCADem válec s `$fn = 12` vyjde s > 400 trojúhelníky
  místo 48 – na PC přeskočeno, ověřeno na serveru), `ScadDesignerTest` (hlavička u prvního renderu i posuvníků, uložený skript bez ní;
  vypršení → druhý render COARSE, `attempts` 2, věta v notes).

## 10. Barva dílu drží přes přepočet, revizi i obnovení stránky (větev `fix/part-color-keep`, 1. 12. 2026 večer)

Roman po nasazení hladkosti posunul posuvník u ozubeného kola: model hladký, ale bílý, ač v dlaždici Barva byla hnědá. Reprodukováno
headless prohlížečem na produkci: kolo ⌀39 × 9 mm se kreslilo jako těleso v barvě filamentu, ⌀39 × 6 mm už prošlo heuristikou „deska“
(`viewer.ts paintByHeight`: nejmenší rozměr pod 20 % nejdelšího → bílý přechod cedulky, barva filamentu se nenanáší). Druhá vada: po
obnovení stránky s `?generation=` se barva ze souboru nenačítala (dlaždice ukazovala výchozí hnědou, ne vybranou).

- `Viewer::setGeometry(..., plain)` / `Stage.show({plain})` / `fileResult(file, {plain: true})`: navržený díl je vždy jedno těleso v barvě
  `setColor()`, nikdy deska ani bronz sochy. `part.ts present()` tak soubor ukazuje.
- Barva se dědí na serveru: `RenderScadDesign::inheritedColors` zkopíruje `part_colors` ze souboru zdrojové generace (posuvníky i změna
  slovy) na nový soubor; `GenerationController::scadDesign` vrací `design.color`; stránka ji po načtení (i z adresy) nastaví do dlaždice
  a vieweru hned, pokud si návštěvník mezitím nevybral jinou (`chosen`), a uloží ji i na novou generaci (`saveColor`).
- Testy: `PartToolTest::test_the_colour_goes_on_the_file…` (posuvníky i revize dědí barvu, `design.color` ji vrací).
