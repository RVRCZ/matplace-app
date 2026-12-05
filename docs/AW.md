# AW. Velká socha, kolo 1 (stránka `/tools/giant`, řez do 300 cm, cena po dílech, záloha)

Stav: 1. 12. 2026, větev `feature/giant-statue`, nenasazeno. Zadání `docs/prompts/velka-socha.md` a `docs/prompts/velka-socha-kolo1.md`, kolo 2
(díly na více strojích, průběh, montážní PDF, doprava, sklad) je ve větvi `feature/giant-farm`.

## 1. Co kolo 1 dělá

Zákazník dá postavu (fotka celé postavy, soubor STL/3MF/OBJ nebo dřívější návrh), zvolí výšku 50–300 cm, stránka postavu zvětší, ukáže řezy,
rozřeže ji na díly pro největší stroj farmy, spočítá cenu po dílech a rovnou založí zakázku. Nad hranicí (15 000 Kč) se platí záloha 60 %,
zbytek před odesláním. Zaplacená zakázka čeká na schválení obsluhou.

## 2. Data (domluvená se session kola 2, neměnit bez dohody)

- Zakázka `kind = print`, `farm_orders.giant = true`, `by_parts = true`, `part_plates` pro **všechny** díly souboru včetně `pins`/`keys`:
  `{part, slot_id, color_id, copies: 1, n, layer, minutes, grams, dims: {x, y, z}}` (`n`, `layer` null u pins/keys). `plates` = počet záznamů.
- Soubor řezu: `origin tool`, `origin_ref life_size`, `tool_params.giant = true` jen z `/tools/giant` (`GiantStatue::cut` předává příznak jako
  `$extra` do `ModelEditor::make`, generické API ho nikdy nenastaví). `tool_params.report.map[]` = `{n, part, cell, lo, hi, volume_mm3, area_mm2,
  layer, drains, down, number_at}`; nově `wall`, `pin_d`, `dropped`, `thin_share`, `base`; `tool_params.pieces[]` má `volume_mm3`, `area_mm2` i pro pins/keys.
- Cena `price['giant'] = {height_cm, parts, grams, minutes, machines, days, boxes, parcel, deposit: {share, amount, rest, rest_paid_at}|null}`,
  `price['quote']['inputs']['parts'] = [{part, minutes, grams, dims}]`.
- Balné `App\Domain\Farm\GiantPacking` (`boxes`, `parcelAllowed`, `price`), config `farm.giant`, nastavení `giant_bed` a `giant_deposit_from`.
- Záloha: `FarmOrder::dueNow()`, `restDue()` (0.0 pro ne-giant a zaplacenou zakázku), `depositOwed()`; `Wallet::hold` drží `dueNow()`,
  `Wallet::holdRest`, `OrderFlow::payRest`, `POST farm/orders/{order}/rest` (kredit; s `card=1` přes bránu, `Payment.context.rest`).
- Stránka zakázky (`describe`): `state.deposit` a `state.giant_quote {parts, grams, days, approval: true, parcel}`; klíč `giant` je kola 2.

## 3. Vzorce

- **Stěna** podle výšky: pod 30 cm 2 mm, do 100 cm 3, do 200 cm 4, výš 5 (`wall_for`, zrcadlo `GiantStatue::wallFor`); `wall` > 0 vyhrává.
- **Výpustě** 10 mm od 100 cm výš, jinak 5. **Kolíky** Ø 6 do 100 cm, 8 do 200, 10 nad; délka 2,5× průměr; límec kolem řezu (`KEEP_AT_CUT` =
  půl délky kolíku + 1 mm, `COLLAR_DEEP` = 13 mm × průměr/6).
- **Podstavec** `base = plate`: disk Ø max(300 mm, úhlopříčka půdorysu × 1,15), výška 30 mm, figura 0,5 mm zapuštěná; pak vyduté a řezané (spodní díly plní písek).
- **Rozpětí před řezem** (`GiantStatue::range`): gramy = povrch souboru × měřítko² × stěna × hustota druhu × `fill_factor` (nejvýš objem), rozpětí ×0,85 … ×1,3;
  počet dílů odhad = buňky plánu × min(1, 0,25 + 2 × zaplnění boxu); minuty = max(vzorec jednoho průměrného dílu, gramy dílu / `g_per_hour` × 60) × počet
  (stejné dno propustnosti jako pevná cena, aby rozpětí neslibovalo méně než řez); cena = `OrderService::priceOfEstimate` (stejná funkce `priceFor` jako
  zakázka, balné v řádku fixed).
- **Pevná cena po řezu**: gramy dílu = `volume_mm3 / 1000 × hustota druhu × fill_factor`; minuty dílu = `max(PreSliceQuote::minutes(...), gramy / g_per_hour × 60)`.
  **`g_per_hour` = 40 je zástupná hodnota**, dokud první skutečný tisk sochy nezměří propustnost (zkušební tisk určí Roman). Důvod: fitovaný vzorec je kalibrovaný
  na dílech desítek až stovek gramů, u kilogramových dílů vychází ~60 g/h, na trysku 0,4 mm moc rychle.
- **Dny**: `days = max(1, ceil((součet minut dílů + počet dílů × changeover_minutes) / (stroje × 24 × 60)))`; `stroje` = počet zapnutých tiskáren farmy, které vezmou
  největší díl (`fits`) a drží cívku zvolené barvy (před volbou barvy: kteréhokoli druhu zvoleného plastu), omezený `farm.giant.max_printers` (> 0) a `farm.giant.days_machines`
  (jen strop, nikdy ne samo číslo). Příklad: 38 kg = 950 strojových hodin, na 10 strojích asi 4 dny, na 2 asi 20 dnů.
- **Záloha**: když `print_total` (v Kč) ≥ `giant_deposit_from` (nastavení, 0 = nikdy): `amount = ceil(total × 0,6)`, `rest = total − amount`. `expected_total` první platby je celková cena.
- **Stránka zakázky nemůže řez odvolat**: `OrderService::reslice` u giant ignoruje `by_parts` a odmítne (`giant_one`) kusy > 1, jiné měřítko i jinou jednotku;
  `farm.ts` box „po dílech“ neukazuje a pole jednotky, rozměrů a kusů má vypnutá (`state.giant_quote`).
- **Doprava**: do `parcel_max_kg` (15 kg) balík nebo vyzvednutí, výš paleta (text, doprava sama je kolo 2). Balné = krabice (po 10 kg) × 60 Kč v řádku fixed.

## 4. API

`GET api/giant/plan?source&height_cm&base&material` → `{planes, cells, parts_max, too_many, too_big, wall, bed, scaled, factor, range, machines, days}`;
`POST api/giant/cut` → `{uuid}` (limiter `giant-cut`, host 3 řezy denně, účet 10; `too_many_pieces` a `too_big` se odmítnou před frontou);
`GET api/giant/{file}/quote` → `{quote: {total, currency, parts, grams, minutes, machines, days, boxes, parcel, deposit, warnings, material}}`;
`POST api/giant/{file}/color`, `GET api/giant/mine`, `POST api/giant/later` (`IntakeRequest` status `later`, bez mailu).
Podložka řezu jediné místo `GiantStatue::bed()`: stroj z nastavení `giant_bed`, jinak největší stroj farmy, od vodorovných stran se odečte 2× `bed_margin_mm`.

## 5. Časy řezu (stavební PC, CPU, zkušební postava 63 k trojúhelníků, rozpažená)

| výška | dílů | čas |
|---|---|---|
| 1 m | 5 | 22 s |
| 2 m | 14 | 24 s |
| 3 m (podložka 400 × 400 × 420, `max_parts` zvednuté na 300, aby řez prošel) | 72 | 30 s |

Mřížka vyduťování má od 1 m 600 buněk na delší straně (`GRID_CELLS_BIG`), ale nejvýš `MAX_GRID_CELLS` = 40 mil. buněk v celém boxu (rozteč podle toho roste;
vzdálenostní transformace nad ní bere kolem 1 GB; server má 16 GB a dva pracovníky fronty). Pod 2 minuty s velkou rezervou. Vlastní postava s rozpaženýma
rukama 3,4 m široká při výšce 3 m by měla přes 99 dílů, stránka to řekne hned („Snižte výšku“) – **socha s rozpaženýma rukama se v kole 1 do 3 m nevejde do
99 dílů**, s rukama u těla ano (otázka pro Romana: zvednout strop dílů, nebo nechat).
Řezy za den: host `farm.giant.cuts_guest` (5), účet `cuts_user` (15); první řez běží hned po vložení modelu ve výchozí výšce, každý pohyb posuvníku je další.

## 6. Záchranná síť do nasazení kola 2

Zaplacená giant zakázka jde dnešní cestou `uploaded` → `PrepareFarmOrder` po dílech; po řezu `waitsForOperator()` (giant vždy) ji drží v `paid`, dokud obsluha neschválí
(`OrderFlow::approve` → queued). Stránka říká „Potvrdíme do 1 pracovního dne, materiál na vás objednáme“. Kolo 2 přidá dílčí zakázky, stroje a zásobu.

## 7. Otázky ze zadání (§4) s použitými výchozími

Záloha 60 % od 15 000 Kč; max. výška 300 cm, max. 99 dílů; krabice 10 kg / 60 Kč; balík do 15 kg; podstavec volitelný; kolíky jako spoj, rybina v „Dalším nastavení“;
barva jedna; ceny a hranice jen z nastavení a configu.

## 8. Odchylky od briefu

- Nastavení `giant_bed` a `giant_deposit_from` jsou v `FarmSettings` a configu, ale **formulář v administraci** (`resources/views/admin/farm/*`) jsem nepřidal, ten patří kolu 2.
- `giant_one` odmítá i změnu měřítka (`scale` ≠ 1), ne jen kopie.
- Barva sochy jde přes `part_colors.body` na souboru řezu (`POST api/giant/{file}/color`), ne přes `color` v `store`; zakázka se otevře na nejbližší cívce.
- Počet dílů před řezem je odhad (buňky plánu × zaplnění), skutečný počet řekne řez.
- `?from=<uuid>` na `/tools/giant` otevře soubor návštěvníka rovnou na jevišti (k odkazům z busty).

## 9. Postava z fotky: celá animace s fází a procenty (5. 12. 2026, `fix/progress-animation`)

Vznik postavy z fotky trvá minuty a stránka ukazovala jen malý štítek s procenty v rohu náhledu. Teď `giant.ts` ukazuje logo
z teček (`particles.ts`) jako busta: okno ustoupí, pod logem je „Vytvářím postavu z fotky…“ a pruh s procenty, model se
nakreslí pod tečkami a ty zmizí, až stojí na scéně („Hotovo, postava je v náhledu.“, klíč `giant.photo.done`). Když se to
nepovede, tečky se rozletí, okno je zpět a stránka dojede k řádku s důvodem (`#giant-msg`). Nahrání souboru a výběr dřívějšího
návrhu mají dál štítek (na telefonu je v okně náhledu vidět). Řez na díly běží dál na pozadí s textem fáze v panelu.

## 10. Poptávka a nabídka (Roman, 5. 12. 2026)

„U celkové kalkulační ceny nad 3000 vždy poptávka, cenu neukazovat, po poptávce připravit nabídku podle kalkulační ceny do e-mailu s podmínkami 60 % předem, 40 % po dodání; záloha by měla pokrýt i případný neodběr na konci.“

- Nastavení `giant_inquiry_from` (Kč, výchozí 3000, 0 = vypnuto) v adminu Velké sochy. `App\Domain\Tools\GiantInquiries`.
- Nad hranicí API stránky (`/api/giant/plan`, `/api/giant/{file}/quote`) cenu ani zálohu vůbec nepošle (`inquiry: true`, dny, díly a váha zůstanou). Stránka ukáže „Cenu pošleme v nabídce“ a formulář poptávky (`POST /api/giant/{file}/inquiry`, jen vlastní střih). Přímá objednávka střihu nad hranicí je odmítnuta (`giant_inquiry`, 422).
- Poptávka: tabulka `giant_inquiries`, e-mail operátorovi (vždy) a zákazníkovi „přijato“. Admin `/admin/farm/giant-inquiries` ukáže kalkulační cenu a tlačítko „Odeslat nabídku“: založí běžnou zakázku střihu pro zákazníka (účet, nebo jeho anonymní relaci) a pošle e-mail s cenou, 60/40, „záloha se při nepřevzetí nevrací“ a podepsaným odkazem (90 dní, `GuestCheckout::orderLink`). Odpověď na e-mail jde na `admin_email`.
- Zakázka nad hranicí má vždy zálohu 60 % (`OrderService::giantBlock`), bez ohledu na `giant_deposit_from`. Zbytek se platí po dodání: předání už není blokované nezaplaceným zbytkem (`FarmOrder::canMoveTo`), doplatek jde i po předání (`OrderFlow::payRest`).
- Cena v nabídce = kalkulační (stejná funkce jako stránka zakázky); ruční úprava ceny v adminu zatím není.
