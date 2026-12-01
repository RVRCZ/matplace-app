# Velká socha: panďulák 0,5–3 m, zvětšit, rozřezat, spočítat, ukázat, tisknout (Roman, 1. 12. 2026)

Roman: „Velké tisky jsou populární, pokud to zvládneme spojit do praktického flow, tak jdeme do toho. Zákazník zadá
panďuláka, zvolí 3 m, zvětšíme, rozřežeme, spočítáme, ukážeme, tiskneme.“ Šestá cesta podle společného vzoru
(docs/prompts/spolecny-vzor-peti-cest.md): okno vstupu, náhled, dlaždice, cena hned, „Objednat za X Kč“.

## 0. Co už máme a co ne (1. 12. 2026)

- Nástroj **životní velikost** (`/tools/edit?op=life_size`, `App\Domain\Tools\ModelEditor`, op `life_size`): zvětší na
  výšku (`height_cm` jen **5–100 cm**), vyduší (stěna 5 mm, výpustě), rozřeže podle podložky (`bed` farm/220/180/vlastní),
  kolíky nebo rybinu, čísla na díly, položí díly řeznou plochou dolů. **Všechny díly uloží do jednoho STL v řadě** a do
  `tool_params` zapíše `parts`, `parts_bbox`, `pieces`, `report` (mapa dílů, spoje, gramy, výpustě). Zakázka 599 (metrová
  víla, 42 dílů) ukázala, že takový soubor jde do zakázky jako **jeden šestimetrový model**: nevejde se, neřeže, odhad
  ceny vyšel 38 tun (opraveno pojistkou, docs/AN.md §27.2 bod 9). `ModelFile::parts()` díly zná (`ModelEditor::partsOf`,
  regex dovolí nejvýš dvouciferné číslo dílu → do 99 dílů).
- **Zakázka po dílech** (`by_parts`, `part_plates`, `OrderService::spoolsForParts`, docs/AN.md §17): každý díl svá
  podložka, cívka na díl; `plates`/`plates_done` a `Dispatcher::estimate`: **podložky jedné zakázky se tisknou za sebou
  na jednom stroji** s výměnou podložky mezi nimi. Rozložení jedné zakázky na víc strojů **neexistuje**.
- Cena před řezem (§27): `PreSliceQuote` z objemu/plochy/výšky jednoho kusu; pro díly se musí počítat po dílech.
- Farma (1. 12.): 10× Kobra S1 250×250×250, 2× Kobra 3 Max **420×420×500**, Core One 248×205×270, Kobra X 260³. Největší
  díly na Maxy, drobné na S1. Barva na stroj (docs AL §19): celá socha v jedné barvě = jen stroje s tou cívkou.
- Čísla pro představu: metrová víla se stěnou 5 mm = 14 kg filamentu, 42 dílů. Trojmetrová má 9× větší povrch:
  se stěnou 3 mm asi 75 kg, 60–100 dílů, zhruba 1 500–2 000 strojohodin = asi 10 dnů na 10 strojích v kuse, materiál
  přes 25 000 Kč. Cena pro zákazníka vyjde v desítkách tisíc; to je u 3m soch běžné (dílny berou 100–300 tisíc).
  Proto musí flow umět **zásobu materiálu, schválení obsluhou a více strojů**, jinak to není praktické.

## 1. Kolo 1 – stránka, cena hned, zakázka po dílech (stránka hotová a nasaditelná sama o sobě)

**Stránka `/tools/giant`** („Velká socha“), tvar busty (`_figure_drop`, dlaždice, cena pod posuvníkem, lišta na telefonu):

1. **Vstup** oknem jako u busty: fotka (→ celá postava naším generátorem, jako `/tools/figure` styl „celá postava“),
   **vlastní 3D model** (STL/3MF/OBJ, i z Printables – Roman 1. 12.: „samozřejmě také z vlastního 3D modelu“), nebo vybrat svůj dřívější návrh (busta, mazlíček, generovaný model).
   Nápověda: „Postava v celku, bez tenkých vyčnívajících částí (meč, anténa) – nebo počítejte s podpěrami.“
2. **Náhled**: model s **mřížkou řezů** (roviny podle největší povolené podložky), číslo dílů, kg filamentu, počet
   dnů tisku; po změně výšky se překreslí bez tlačítka. Náhled nerozřezává (to je drahé), jen kreslí roviny z téhož
   výpočtu, jaký použije řez (`ModelEditor` → funkce, která z bboxu a podložky vrátí roviny; viz `report.planes`).
3. **Dlaždice v pořadí**: výška (posuvník **50–300 cm**, krok 10, výchozí 180 „jako člověk“), provedení
   (hladký / s podpěrami pro vyčnívající části – jen informace, rozhodne řez), podstavec (bez / deska 30 cm se
   závažím – spodní díly se plní pískem výpustěmi, viz §3), barva (jedna; dvě barvy až v dalším kole). „Další
   nastavení“ sbalené: tloušťka stěny (auto podle výšky: ≤ 100 cm 3 mm, ≤ 200 cm 4 mm, nad 5 mm), spoj (kolíky
   výchozí, rybina), čísla na díly (ano).
4. **Cena hned**: součet **ceny před řezem po dílech** – pro každý díl `PreSliceQuote::minutes` z jeho bboxu
   (`parts_bbox`) a gramů z `report.map[].volume_mm3` (vydušené díly mají objem v reportu, odhad gramů je tedy přesný
   na stěnu), sečíst, + `fixed_fee` jednou, + sada kolíků (zdarma, jsou v souboru), + balné podle kg (§3). Dokud
   není rozřezáno (vstup právě nahrán), ukázat **rozpětí** z povrchu modelu × stěna × hustota a z počtu buněk
   mřížky; po řezu (běží na pozadí hned po volbě výšky, viz níže) **pevná cena**. Tlačítko „Objednat za X Kč“;
   nad určitou částku (`giant.deposit_from`, návrh 15 000 Kč) místo plné platby **záloha 60 %** (Roman 1. 12.) a zbytek
   před odesláním. Pod tlačítkem: „Tisk trvá asi N dnů, díly dostanete očíslované s kolíky a plánem
   sestavení.“
5. **Řez**: po volbě výšky se spustí `life_size` na pozadí (fronta `ai`/`default`, stejně jako dnes editor), s
   podložkou = největší stroj, který smí tisknout zákaznické zakázky a je zapnutý v nastavení (`giant.bed` výchozí
   Kobra 3 Max 420×420×500; když Maxy nejedou, 250³), `height_cm` až 300 (rozšířit `ModelEditor::RANGES`), stěna
   podle §1.3. Stránka mezitím ukazuje rozpětí a „připravuji díly…“; hotovo → pevná cena, počet dílů, kg, dny.
   Nad 99 dílů řez odmítne s radou snížit výšku (regex v `partsOf` a čitelnost čísel na dílech).
6. **Zakázka**: `NextStep::direct` rovnou na stránku zakázky; zakázka **po dílech** (`by_parts`, `part_plates` pro
   všechny díly v jedné barvě), `plates` = počet dílů, `est_minutes`/`est_grams` součty, cena ta z nástroje
   (závazná jako §27, stejný práh zadržení po řezu). **Kind `giant`** (nový `FarmOrder::KIND_*` nebo příznak), aby
   farma věděla, že jde o velkou zakázku: vždy **čeká na schválení obsluhou** (`require_approval` jen pro tento
   druh), stránka to říká („Potvrdíme do 1 pracovního dne, materiál na vás objednáme“).
7. **Náhradní řešení**, když řez nezvládne (díra v síti, příliš tenké části): stránka to řekne hned, nabídne
   „nahrát jiný model“ nebo e-mail „dáme vědět“ (stream aktivity), bez slibu člověka.

**Administrace (kolo 1 minimum)**: zakázka ukazuje počet dílů, kg po barvách proti zásobě (`availableGrams` cívek té
barvy na všech strojích + sklad, pokud ho vedeme; jinak jen cívky), tlačítko Schválit / Zrušit s vrácením peněz
(existuje), odkaz na mapu dílů (JSON z reportu stačí, PDF v kole 2).

**Testy**: `tests/Feature/GiantStatueTest.php` – rozpětí před řezem, pevná cena po řezu = součet dílů, 99+ dílů
odmítnuto, zakázka po dílech s `plates` = díly, čeká na schválení, záloha 60 % nad hranicí a doplatek před odesláním, platba pod hranicí celá,
texty cs/en/es, telefon (lišta). `ModelEditor` test výšky 300 a stěny podle výšky.

## 2. Kolo 2 – farma: díly na více strojích, průběh, montáž, doprava

1. **Jedna zakázka, více strojů**: podložky zakázky `giant` se rozdávají všem strojům, které mají tu barvu a vejde se
   jim díl (`fits`), největší díly Maxům; každá podložka svůj `FarmPrintJob`, `plates_done` roste z více strojů,
   `Dispatcher::estimate` počítá paralelně (dokončení = max přes stroje). Návrh provedení: podložka = fronta sama
   o sobě (`plate` záznam s dílem, strojem, stavem) místo dnešního „další podložka téhož stroje“; nebo dílčí
   zakázky-děti po strojích s rodičem pro zákazníka. Rozhodne stavitel po čtení `Dispatcher`/`OrderFlow::platePrinted`,
   jednodušší vyhrává; zákazník vidí jednu zakázku.
2. **Stránka zakázky**: dílů hotovo / celkem, obrázek s vybarvenými hotovými díly (mapa z reportu), odhad dokončení.
3. **Montážní plán** PDF (dompdf): mapa dílů s čísly po vrstvách, spoje (kolíky kam), pořadí lepení odspodu,
   lepidlo (CA + aktivátor, nebo epoxid), tmel na spáry, plnění spodních dílů pískem výpustěmi, kotvení podstavce.
   Jde se zásilkou i ke stažení na stránce zakázky.
4. **Balení a doprava**: krabice po ~10 kg (`packaging`), nad 15 kg jen osobní odběr nebo individuální doručení
   (existuje, cena obsluhou – paleta). Stránka to říká předem u ceny („doprava: paleta, cenu domluvíme“ / „vyzvednutí“).
5. **Zásoba**: před schválením obsluha vidí, kolik kg které barvy chybí; jednoduchý sklad cívek (počet × 1 kg) v
   nastavení farmy, pokud zatím nevedeme.

## 3. Technika, kterou řez musí umět (ModelEditor `life_size`, Python)

- Výška do 300 cm; stěna podle výšky (§1.3), výpustě 10 mm u dílů dole (plnění pískem), kolíky větší u velkých dílů
  (průměr 8–10 mm). Díly položené řezem dolů (`lay`), čísla vyražená uvnitř, ne na pohledové ploše.
- Tenké části (prsty, meč) pod 2× stěna: zesílit nebo hlásit; řez je nesmí roztrhnout na drobky (práh objemu dílu,
  drobky sloučit se sousedem nebo zahodit s hlášením).
- Čas: 1 m víla 27 s úprav; 3 m postava bude víc trojúhelníků – držet řez pod 2 min, jinak decimace vstupu (máme).

## 4. Otázky pro Romana (výchozí v závorce, dá se stavět bez nich)

1. Maximální výška v prvním kole (300 cm, ale první skutečný tisk do 150 cm jako zkouška, než se otevře víc).
2. Záloha: **60 % nad 15 000 Kč, zbytek před odesláním** (Roman 1. 12. rozhodl); hranice 15 000 Kč zůstává k potvrzení.
3. Každá velká zakázka čeká na schválení obsluhou kvůli materiálu (ano).
4. Zkušební tisk: metrová postava na zkoušku flow (14 kg materiálu, asi 2 500 Kč) – kdy a která (až řekneš).

## 5. Kdo co staví

| Kolo | Session | Větev |
|---|---|---|
| 1 stránka + řez do 300 cm + cena po dílech + zakázka po dílech + schválení | b8 (po AI návrháři) | feature/giant-statue z origin/main |
| 2 více strojů + průběh + montážní PDF + doprava + zásoba | 97 nebo 45 po dopise dopisem | feature/giant-farm |

Koordinátor 5a: nasazení jen na Romanovo „nasaď“; zkušební tisk jen na jeho slovo.
