# Doprava dopisem do schránky – jen ploché lehké věci (Roman, 1. 12. 2026)

Roman: „doplnit dopravu v dopise jen u plochých lehkých věcí.“ Důvod: klíčenka za 49–89 Kč jede dnes Z-BOXem za 99 Kč,
doprava je dražší než výrobek; malí prodejci na Fleru posílají jmenovky obyčejně v dopise za pár desítek korun.

## 1. Co zákazník dostane

- Na stránce zakázky třetí způsob doručení **„Dopisem do schránky“** (`Shipping::LETTER = 'letter'`) vedle výdejního
  místa a doručení domů, jen když se zakázka do dopisu vejde (§2) a jde do Česka. Cena z tabulky
  `config farm.shipping.zones.CZ.letter` (**návrh 39 Kč / 1,60 €**; známka na obyčejné psaní do 50 g stojí 31 Kč,
  obálka pár korun – částku potvrdí Roman).
- Pod volbou věta: „Obyčejný dopis bez sledování, obvykle do pěti pracovních dnů. Vhodné pro ploché lehké věci.“
  Formulář adresy stejný jako u doručení domů (`#farm-address`, jméno, ulice, město, PSČ; telefon nepovinný).
- Po odeslání stránka zakázky říká „Odesláno dopisem dne …, bez sledovacího čísla“, žádný odkaz na sledování.
  E-mail zákazníkovi totéž (nová šablona nebo varianta dnešního „odesláno“ bez čísla zásilky).

## 2. Kdy se dopis nabídne (`Shipping::letterFits($order)`, podle čísel zakázky, ne podle nástroje)

- Země doručení CZ (první kolo; SK a EU až podle zájmu, psaní do zahraničí má jiný ceník).
- **Váha**: gramy všech kusů (`actual_grams`, před řezem `est_grams` z odhadu) + obálka `letter.packaging_g` (15 g,
  bublinková C5) ≤ `letter.max_g` **40 g** (pošta dovolí 50, rezerva na odhad).
- **Rozměry jednoho kusu** jak se tiskne (`check.piece_dims`/`check.dims`, před řezem `bbox × unit_scale × scale`),
  strany seřazené: nejmenší ≤ `letter.thickness_mm` **15 mm**, prostřední ≤ 150 mm, největší ≤ 215 mm (vnitřek
  bublinkové obálky C5; pošta dovolí dopis do 2 cm tloušťky – ověřit v platném ceníku, PDF na webu pošty bylo 404).
- Kusy: `copies` ≤ `letter.max_copies` 3 a součet váhy podle bodu výše; víc kusů = balík.
- Nikdy: zakázka po dílech (`by_parts`), individuální doručení, soška/busta/mazlíček (jsou tlusté, vypadnou samy
  rozměrem, ale ať to test pokryje), zakázka s `tooBig`.
- Po řezu se podmínka přepočítá ze skutečných čísel. Když už se do dopisu nevejde (těžší, než odhad řekl): zakázka
  zůstane `paid` a čeká na obsluhu jako u drahého řezu (`price.hold`-ový mechanismus, docs/AN.md §27.2 bod 5, důvod
  `letter`), obsluha ji pošle jako balík nebo napíše zákazníkovi. Bude to vzácné, rezerva v §2 je na to.

## 3. Obsluha (administrace)

- V bloku zásilky zakázky **„Dopis“** místo tlačítka „Nová zásilka“ (Zásilkovna se nevolá): adresa příjemce,
  tlačítko **„Vytisknout adresu“** (PDF štítek 105 × 74 mm nebo A6: příjemce velkým, zpáteční adresa farmy malým,
  číslo zakázky) a tlačítko **„Odesláno“** (`shipped_at` teď, stav jako u předaného balíku, e-mail zákazníkovi).
- Seznam zásilek / stream aktivity: dopisy vidět stejně jako balíky, se slovem „dopis“.
- Nastavení farmy: `delivery_modes` umí `letter` (vypnout jedním přepínačem), částka a limity v nastavení vedle dopravy.

## 4. Kód – kam to patří

- `app/Domain/Farm/Shipping.php`: konstanta `LETTER`, `KINDS` + `'letter' => 'letter'`, `price()` pro dopis (jen zóna
  CZ, bez váhových pásem), `letterFits()`, `offer()` nabídne dopis jen když sedí; `isLocal` zůstává false (má adresu).
- `config/farm.php` `shipping`: `zones.CZ.letter => ['CZK' => 39, 'EUR' => 1.60]`, blok `letter` (max_g 40,
  packaging_g 15, thickness_mm 15, mid_mm 150, long_mm 215, max_copies 3), `delivery_modes` výchozí beze změny
  (zapne Roman v administraci), nebo zapnuto – rozhodne Roman.
- `OrderFlow::pay` / `OrderController::pay`: dopis vyžaduje adresu jako doručení domů; `expected_total` jako dnes.
- `PrepareFarmOrder` po řezu: kontrola `letterFits` u zaplacené zakázky s dopisem → hold s důvodem `letter`.
- Stránka zakázky (`resources/views/farm/order.blade.php`, `resources/js/calc/farm.ts`): třetí volba, stejná adresa;
  texty cs/en/es v `lang/src/letter_shipping.json` (klíče `farm.delivery.letter`, `farm.delivery.letter_hint`,
  `farm.order.ship.letter`, `farm.order.tl.letter`, admin `farm.admin.letter.*`).
- Admin: `resources/views/admin/farm/order*.blade.php` blok zásilky, štítek jako PDF přes `barryvdh/laravel-dompdf`,
  které už v projektu je (nehledat novou knihovnu).
- Docs: nový odstavec v docs/AN.md u dopravy (§ o Zásilkovně) a řádek v docs/AO.md u stránky zakázky.

## 5. Testy (`tests/Feature/FarmLetterShippingTest.php`)

- Klíčenka 50 × 30 × 4 mm, 8 g, 1 ks, CZ → dopis nabídnut za 39 Kč; totéž 3 ks → ano; 5 ks → ne (kusy); 5 ks po 12 g → ne
  (váha).
- Busta 80 mm vysoká → ne (tloušťka). Cedulka 240 mm dlouhá → ne (délka). Doručení na Slovensko → ne.
- Platba s dopisem bez adresy → 422 s dnešní hláškou „vyplňte adresu“; s adresou → zaplaceno, `delivery = letter`,
  `shipping` v ceně 39 Kč.
- Po řezu 60 g skutečných → zakázka čeká na obsluhu s důvodem `letter`, e-mail obsluze.
- Admin „Odesláno“ → `shipped_at`, e-mail zákazníkovi bez sledovacího čísla, stránka zakázky „Odesláno dopisem“.
- `delivery_modes` bez `letter` → volba se nenabídne ani zakázce, která by se vešla.

## 6. Čeho se vyvarovat

- Nabízet dopis podle názvu nástroje („klíčenka“) místo podle rozměrů a váhy – pak se nabídne tlustému přívěsku a
  nenabídne ploché cedulce ze souboru.
- Volat Zásilkovnu, vymýšlet sledování nebo dobírku. Dopis je bez sledování; kdo chce jistotu, má Z-BOX.
- Slibovat termín. „Obvykle do pěti pracovních dnů“ a dost (pošta od 2026 doručuje ekonomické psaní do pátého
  pracovního dne).

## 7. Otázky pro Romana (stavět se dá bez nich, výchozí v závorce)

1. Částka pro zákazníka (39 Kč). 2. Obyčejně, nebo doporučeně za 83 Kč jako druhá volba (jen obyčejně). 3. Když dopis
nedojde do 10 pracovních dnů: jednou vytisknout a poslat znovu zdarma (ano – stojí to desítky korun). 4. Zapnout hned
po nasazení (ano).
