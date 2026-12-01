# AI návrhář dílů, kolo 2: stránka nástroje ve tvaru busty – zadání pro stavbu

Větev `feature/ai-designer` nad `origin/main` (b94d6264, kolo 1 je nasazené; docs/AV.md), worktree `C:\matplace-activity-wt`.
Datum 1. 12. 2026. Rámec: `docs/prompts/spolecny-vzor-peti-cest.md` (Roman: „Sjednotit. Pro tyto a pak mrkneme na další
tools.“), řádek „Náhradní díl“ v jeho §3. Přečti ho celý, pak docs/AV.md a docs/prompts/ai-navrhar.md (kolo 1, včetně
„Další iterace“ na konci).

## Cíl

Náhradní díl dostane **vlastní stránku nástroje `/tools/part`** se stejným tvarem a ovládáním jako busta
(`/tools/figure`): okno s fotkami uprostřed, náhled, dlaždice, cena hned, jedno tlačítko rovnou do zakázky, lišta dole
na telefonu. Kolo 1 (stránka návrhu v kalkulačce, posuvníky, `POST intake/{t}/param`) zůstává funkční pro odkazy, které
už existují, ale nová cesta vede sem.

## Cesta zákazníka (v tomhle pořadí, jako u busty)

1. **Vstup jedním oknem** (`resources/views/tools/_figure_drop.blade.php` jako vzor, ne kopie se dvěma kódy: udělej
   z něj include s parametry, nebo nový `_part_drop.blade.php`, který sdílí styl a skript s bustou, co jde): **až tři
   fotky s nápovědou** „samotný díl“ · „kam patří“ · „vedle pravítka“ (každá nepovinná, první stačí; stejné
   `put()`/náhledy/křížky jako sides u busty, mobil „Vyfotit“, počítač „Nahrát fotku“ + drop) **a věta** („co to je a
   kam to patří“, textarea, nepovinná, předvyplněná z rozcestníku). Bez fotky i bez věty stránka jen čeká (šedá věta
   pod tlačítkem, co chybí, vzor `payBlocker`/`say` na stránce zakázky).
2. **Dotaz na rozměry s odhadem** hned po první fotce nebo po větě (debounce, jedno volání): nový druh otázky
   návrháři `ScadDesigner::askDimensions(material)` → `{ok, kind_en, questions: [{key, label:{cs,en,es}, estimate,
   unit, min, max, step, source: given|photo|default}] (≤ 3), note:{cs,en,es}}`. Model se ptá jen na to, bez čeho díl
   nejde udělat (u kola počet zubů a vnější průměr; u botky průměr trubky), **každé pole má předvyplněný odhad**
   (z proporcí fotky, z pravítka, nebo rozumná výchozí hodnota) a štítek zdroje jako v kole 1. Políčka se ukážou
   pod fotkami v okně (číselná, `step="any"`), zákazník jen potvrdí nebo přepíše. Když model odpoví `ok=false`,
   rovnou krok 6. Endpoint `POST /api/part/ask` (fotky + věta + `intake` token, throttle jako `intake`), odpověď se
   uloží do intake (`answer.part_ask`) a nepočítá se do volných návrhů (je levná), ale `throttle:intake` ji drží.
3. **„Navrhnout díl“** (`figure-create` vzor): `POST /api/part/design` {fotky, věta, answers {key: value}, intake} →
   stejná generace jako kolo 1 (`GenerationService::fromIntakeScad` rozšířené o fotky z nástroje: fotky se uloží
   jako u busty do `photos/…`, návrhář je dostane všechny tři jako `images`, po hotové generaci se smažou jako u
   busty `forgetPhotos`; bez intake tokenu vznikne intake `kind = text|photo` s `route = design` na místě, aby
   počty a admin viděly totéž). Tečky v náhledu, průběh, `address(token)` do URL (`?generation=<token>` jako busta),
   návrat na stránku obnoví model. Odpovědi na rozměry jdou do `description.answers` jako `{key: value}` a do výzvy
   jako `<answers>` s klíči (ne jako otázky z rozcestníku).
4. **Náhled uprostřed** (`stage.fileResult`), pak **dlaždice** v pořadí: **Rozměry** (posuvník + číslo na každý
   parametr skriptu, štítky zdroje, „Odvozené rozměry“ z echo; přepočet = `POST /api/generate/{t}/params` z kola 1,
   překreslí se samo, lišta/tlačítko mezitím zamčené) → **Velikost** se u dílu NEukazuje (rozměry jsou dílu vlastní;
   `size-generated` schovat jako v kole 1) → **Barva** (jedna, z palety nástroje jako u busty). Všechno ostatní
   (materiál, kvalita, pevnost, podpěry, počet kusů) pod jedno sbalené rozbalení **„Další nastavení“** (`<details>`,
   klíč `toolpage.more` ve třech jazycích, pokud neexistuje). „Chcete něco změnit?“ slovy = `generate.refine` z kola 1,
   pod dlaždicemi jako u busty „přání“.
5. **Cena hned** pod dlaždicemi: dokud není závazná cena před řezem (staví session 5a, `feature/preslice-quote`;
   až bude v main, doplní se sem), ukazuj **rozpětí z odhadu** stejným mechanismem jako kalkulačka
   (`resources/js/calc/rough.ts`, `config('pricing.rough')`, objem/plocha/bbox z geometrie, materiál a kusy z
   panelu), formát „od X do Y Kč“ (`calc.estimate_range`/`search.price_range` texty, měna návštěvníka). **Nikdy
   „cenu spočítáme po stisku“.** Tlačítko **„Přejít k tisku“** (`param.go.order`, `NextStep::text`) dokud je jen
   rozpětí; až přijde závazná cena, bude „Objednat za X Kč“ (připrav label jako funkci ceny). Tlačítko = `Stage.go`
   + `Stage.leave` rovnou do zakázky (`cfg.order`, `NextStep::direct('part')`), bez stránky kalkulace. Pod ním věta
   `param.go.hint.order`. Na telefonu lišta dole `[data-action-bar][data-for="tool-go"]` se stejným tlačítkem a cenou
   (vzor `#farm-price-bar` a goBar u busty: ukáže se až s prvním modelem).
6. **Když to stroj nezvládne** (`ok=false`, opravy vyčerpané, render selhal): říct to hned v okně/náhledu
   (`sayInDrop` vzor) a nabídnout dvě cesty, které nikoho nestojí čas: **„Nahrát vlastní model“** (odkaz na hlavní
   stranu s oknem souboru, `route('home')` + co kalkulačka očekává) a **„Dejte mi vědět e-mailem“** (pole e-mail +
   souhlas → uloží se jako `IntakeRequest` s `status = later` (nová konstanta) bez e-mailu zákazníkovi, který by
   sliboval hodiny; na stránce „Díky, máme to. Až to půjde, napíšeme.“; v administraci ve streamu aktivity a v
   detailu intake). **Žádný slib člověka** nikde v textech.

## Rozcestník

- `IntakeRouter::TOOLS` dostane `part` (`takes`: „a photo or words of a technical part with dimensions: a gear, a
  bracket, a cap, a spacer, an adapter, a spare part, something that has to fit“, `makes`: „the part as a parametric
  3D model with exact dimensions, sliders for every size“, `when`…). Pravidlo v systémové výzvě (dnes „`human`: only
  parts with dimensions…“) se změní: technický díl → `tool part`; `human` zůstane jen pro „words that describe no
  thing at all“ a pro věci, které vůbec nejdou (ale i ty raději `part` s nízkou jistotou). `questions` zůstávají.
- Stránka nástroje čte `?intake=<token>` jako ostatní nástroje (`ToolCfg.intake`, `IntakePrefill`, `IntakeService`
  „tool page opened with ?intake“): fotka rozcestníku se předá do okna jako první fotka, text do věty.
- `describe()`: `start_param` v bublině se nabízí jen, když trasa zůstala `human` (tool `part` skrytý); jinak platí
  běžná cesta nástroje (přímé otevření při jistotě ≥ práh). Test z kola 1 uprav, ať to odpovídá.
- `IntakeDesign::paramEnabled()` platí i pro stránku: vypnutý přepínač = stránka říká „nástroj je dočasně
  nedostupný“ (`available` ve `tools.page` jako busta s `$generator`) a rozcestník `part` nevrací (TOOLS podmíněně,
  jako skryté nástroje přes `ToolVisibility`).

## Registrace nástroje

`config/tools.php` `'part' => ['route' => 'tools.part', 'intent' => 'create', 'categories' => [vhodná existující
kategorie], 'available' => true, 'seo' => ['examples' => []]]`; `routes/web.php` `Route::get('/tools/part',
[ToolsController::class, 'part'])->name('tools.part')`; `ToolsController::part` podle `figure`; `ToolSeo` URL, texty
`lang/*/tools.php` (title, lead) + `lang/*/tools_seo/part.php` jako u busty (title „Náhradní díl na míru z fotky nebo
popisu (3D tisk)“, meta, FAQ: co umí, co ne, cena, pasování); `resources/js/calc/part.ts` s `bootPart(stage)` a
registrací modulu tam, kde je `figure`; blade `resources/views/tools/part.blade.php` s `@extends('tools.page',
['tool' => 'part', 'module' => 'part', …])`. Nástroj do `ToolSeo`/sitemap/„Všechny nástroje“ jako ostatní.

## Pevná rozhodnutí

- Bez migrace (`IntakeRequest.status = later` je jen nová hodnota; ověř délku sloupce).
- Kolo 1 zůstává: `RenderScadDesign`, `ScadDesigner`, `generate.params/refine/source`, stránka návrhu v kalkulačce.
  Nové je: `askDimensions`, fotky z nástroje do návrháře, stránka `/tools/part`, trasa `part` v rozcestníku, `later`.
- Fotky z nástroje: stejná moderace jako u busty (`photo_rejected` → věta a křížek na té fotce), stejné zmenšení na
  2 000 px (`shrinkPhoto`), stejný souhlas (`_consent_row`, u dílu text „fotka je moje / smím ji použít“).
- Žádný `php artisan migrate*`, žádné nasazení, server nesahat.

## Testy

`tests/Feature/PartToolTest.php`: stránka 200 s oknem a třemi nápovědami; stránka s vypnutým přepínačem říká
nedostupné; `POST /api/part/ask` s fotkou objektu → `FakeAssistant` kind `designer` dostane `images` a odpověď
s políčky se vrátí a uloží do intake; `POST /api/part/design` → generace `scad` s `description.answers {key: value}`,
fotky uložené a po hotové generaci smazané, `FakeScadRenderer` render, `ModelFile`; `?intake=` předá fotku a text;
rozcestník s technickým dílem → `tool part` (IntakeTest styl, FakeAssistant answer `tool_key: part`); neúspěch →
`later` request bez mailu (`Mail::fake`, `assertNothingQueued`); `NextStep::direct('part')` → `cfg.order` na stránce.
Spusť i `ScadDesignerTest`, `IntakeTest`, `IntakeRerouteTest`, `HomeRouterPageTest`, `FigureToolTest`,
`ToolsFlowTest`, `ToolSeoTest` (pokud existuje) a `npm run build`. Testy do logu ve scratchpadu, nikdy `timeout | grep`;
**nikdy dva testovací běhy souběžně** (generování pak končí `failed`).

## Dokumentace

docs/AV.md nová kapitola „Kolo 2: stránka nástroje“ (cesta, endpointy, co není ověřené: skutečné odpovědi modelu na
`askDimensions`, posuvníky v prohlížeči, cena před řezem čeká na 5a) a řádek v `docs/prompts/spolecny-vzor-peti-cest.md`
§3 u náhradního dílu „postaveno, viz AV.md“. Texty ve třech jazycích přes `lang/src/ai_designer_2.json` + `lang_add.py`,
JSON ověřit načtením.

## Pravidla domu

Komentáře anglicky, proč ne co; žádné `Log::info`; `git status` před zápisem; commity česky s řádkem
`Co-Authored-By: Claude Fable 5.1 <noreply@anthropic.com>`; nepushovat; závěrečná zpráva se soubory, čísly testů,
výstupem buildu, co není ověřené, odchylkami s důvodem.
