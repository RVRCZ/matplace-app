# Závazná cena před řezem a soubor rovnou do zakázky (Roman, 1. 12. 2026)

Roman: „Nikdo nechce čekat, čekali už při nahrávání modelu, pokud byl velký, nebo při generování. Jak na cenu skoro
hned a po objednání dořezat a spustit?“ a k souboru z Printables: „Proč nepřejdeme rovnou do výběru barev?“
Rozhodnuto 1. 12. („Sjednotit“, docs/prompts/spolecny-vzor-peti-cest.md §3): **cena je známá hned, závazná,
zákazník zaplatí, řez proběhne až po zaplacení a tisk se spustí sám.** Soubor z hlavní strany jde rovnou do zakázky.

## 0. Co platí dnes a zůstává

- Řez na slovo zákazníka (`farm.slice_on_demand`, docs/AN.md §26): každá nová zakázka vzniká ve stavu
  `awaiting_choices`, stránka ukazuje volby a tlačítko „Spočítat cenu“ (`#farm-slice-start`), cena je až po řezu
  (`PrepareFarmOrder::price` → `OrderService::priceFor` z `est_minutes`/`est_grams`), platit jde až ze `sliced`
  (`OrderFlow::pay`, `payFromCard`).
- **Cesta „zaplaceno, pak řez“ už existuje:** `OrderFlow::pay` po platbě, když cívka sedí v jiném stroji nebo s jiným
  profilem, zakázku vrátí do `uploaded`, pustí `PrepareFarmOrder`, a `PrepareFarmOrder::price` s `paid_at !== null`
  nechá cenu, jak byla zaplacená, a zakázku pošle `sliced → paid → queued` (nebo čeká na schválení
  `require_approval`). **Tuhle cestu použijeme pro každou zakázku.**
- Pevné ceny sošek (`StatuePrice`, `OrderService::withStatuePrice`), slevové kódy (`Coupons::applyToPrice`),
  odměna designéra (`withRoyalty`), doprava (`Shipping::price`, `parcelGrams` z `est_grams`) – vše se skládá
  v `priceFor` a musí to tak zůstat; cena před řezem jde touž funkcí, jen s odhadnutými minutami a gramy.

## 1. Odhad minut a gramů bez řezu (změřeno 1. 12. na 317 zakázkách z produkce)

- **Gramy:** `App\Domain\Calculation\RoughEstimator::estimate(volume_mm3, area_mm2, kind, quality, infill, supports, scale)`
  sedí (skutečné/odhad medián 1,01, p10–p90 0,86–1,23). Výplň podle pevnosti: `FarmSettings strengths[strength].infill`.
- **Minuty** z RoughEstimatoru jsou pro farmu moc nízké (medián 1,46×), proto vlastní vzorec nafitovaný na našich tiscích:
  `minutes = exp(0.50 + 0.48·ln(g) + 0.15·ln(h) + 0.28·ln(a) + 0.27·s + rodina + kvalita)`,
  kde g = odhadnuté gramy jednoho kusu, h = výška při tisku v mm (`check.dims.z`, bez něj box souboru × měřítko),
  a = povrch jednoho kusu v cm² (`area_mm2` × měřítko² / 100), s = 1 s podpěrami, 0 bez; rodina stroje: kobra-x +0,09,
  core-one +0,16, kobra-3-max −0,10, ostatní 0 (podle `FarmPrinter::key` prefixu); kvalita: fine +0,54, standard +0,12,
  draft 0. Podpěry `auto`: s = rampa podílu převisů jako `ShapeRange` (0 při 5 %, 1 při 30 %; podíl z poslední
  `Calculation.rough.shape.overhang_share` souboru, viz `OrderController::estimateFor`), bez údaje s = 0,5.
  Přesnost v korunách: polovina zakázek do ±10 Kč, devět z deseti mezi −66 a +35 Kč (medián tisku 199 Kč).
- Koeficienty do `config/farm.php` (`quote.minutes`), ať se dají doladit bez kódu; více kusů = × kusů (minuty i gramy).
- Třída `App\Domain\Farm\PreSliceQuote` (nebo `Quote`): `estimate(FarmOrder, FarmPrinter, FarmMaterial): array{minutes, grams, inputs}`
  + jednotkový test proti pár ručně spočítaným hodnotám (jako `RoughEstimatorTest`).

## 2. Průběh zakázky

1. **Stránka zakázky ve stavu `awaiting_choices` ukazuje cenu hned.** `OrderController::state` (`price`, `shipping`,
   `colors[].price`) se u nezaplacené neřezané zakázky plní z `OrderService::quoteFor(order, printer, …)` =
   `priceFor` nad odhadem (nastaví `est_minutes`/`est_grams` z odhadu, do `price['quote'] = ['minutes', 'grams', 'inputs']`).
   Žádné „Spočítat cenu“, žádné rozpětí (`estimate` v stavu může zmizet i pro velký model; `#farm-estimate` blok
   pryč, `#farm-await-note` pryč). Změna volby nebo barvy → stejný požadavek jako dnes (`reslice` s volbami), ale u
   neřezané zakázky server jen uloží volby a vrátí stav s novou cenou, **nic neřeže** (odpověď do 200 ms, cena se
   vymění s prstencem jako dnes). `stalePrice`/„Přepočítat cenu“ zůstává jen pro zakázku, která už řez má (po platbě
   se nemění).
2. **Platba z `awaiting_choices`** (`OrderFlow::pay` i `payFromCard`, host i účet, kredit i karta): před držením
   peněz se `est_minutes`/`est_grams` a `price` nastaví z odhadu (kontroly `machineFor` „dost materiálu“ a
   `parcelGrams` tím dostanou gramy); `expectedTotal` se porovná s cenou z odhadu; po `STATUS_PAID` zakázka **vždy**
   přejde do `uploaded` (`stage` `slicing`, událost „sliced after payment“) a spustí `PrepareFarmOrder` – stejná větev,
   kterou dnes bere „reslice for …“. Malý i velký model, bez rozdílu.
3. **Po řezu** (`PrepareFarmOrder::price`, větev `paid_at !== null`): spočítat skutečnou cenu (`priceFor` nad
   nařezanými čísly) a uložit do `price['sliced_total']` + `price['sliced_print_total']`, **cena zákazníka zůstává
   slíbená** (i když je skutečná nižší). Když skutečná cena tisku přesáhne slíbenou o víc než
   `farm.quote.hold_percent` (30) **a** zároveň o víc než `farm.quote.hold_czk` (50 Kč): zakázka zůstane v `paid`
   a čeká na obsluhu jako při `require_approval` (`price['hold'] = ['sliced' => X, 'quoted' => Y]`, `waitsForOperator`
   to musí znát); mail obsluze (`adminPaid` situace `hold`, text „Cena po řezu X Kč proti slíbené Y Kč“); admin stránka
   zakázky to ukáže vedle tlačítek **Schválit** (existující `approve` → `queued`) a **Zrušit** (vrací peníze, existuje).
   Jinak rovnou `queued` jako dnes (`require_approval` a individuální doručení platí dál).
4. **Když řez selže** (nečitelný model, nevejde se, Orca spadne): dnešní `fail()` → `failed`; zaplacená zakázka ve
   `failed` musí dostat peníze zpět a zákazník zprávu „model se nepodařilo připravit, peníze jsou zpět v kreditu /
   na kartě“ – ověř, co `OrderFlow` při `failed` zaplacené zakázky dělá (vrácení při `cancelled` existuje), a doplň
   tak, aby obsluha nemusela nic ručně.
5. **Stránka zakázky po zaplacení** říká „Připravujeme tisk“ (řez trvá obvykle do minuty: p50 12 s, p90 48 s),
   pak průběh jako dnes (přišpendlený model, kamera). Stav `uploaded` zaplacené zakázky už stránka zná
   (větev „reslice po platbě“), zkontroluj texty cs/en/es.
6. **Texty:** u ceny „Cena je konečná“ místo poznámky o odhadu; věta pod tlačítkem zůstává (`param.go.hint.order`).
   Pro busty a mazlíčky se nic nemění (pásmo vyhraje i nad odhadem, `withStatuePrice`).
7. **Přepínač** `farm.quote_before_slice` (env `FARM_QUOTE_BEFORE_SLICE`, výchozí zapnuto). Vypnuto = dnešní
   chování (tlačítko „Spočítat cenu“, platba až po řezu). Sada testů běží s `FARM_SLICE_ON_DEMAND=false`, kde se nic
   nemění; nové testy zapnou oba přepínače.

## 3. Soubor z hlavní strany rovnou do zakázky

- Dnes: rozcestník (`IntakeService`, docs/AN.md §22 F) pošle 3D soubor do kalkulace (`route('home').'?open=uuid'`),
  tam „Pokračovat k barvám a ceně“ (`bootFarmCta`) založí zakázku (`POST farm.orders.store`).
- Nově: rozcestník pošle na kalkulaci s `&go=1`; stránka kalkulace s `go=1` **sama** počká na zpracování souboru
  (jako `tool_page.ts Stage.leave` u nástrojů) a pošle `farm.orders.store` (`from=home`), pak přejde na zakázku.
  Zákazník vidí jen „Převádím formát…“ a je v zakázce s cenou. Když zakázku založit nejde (zavřená farma, limit
  hosta, nečitelný soubor, tržiště), zůstane kalkulace s důvodem u tlačítka (`mp_order_refused`, AN.md §26.2).
- Stránka kalkulace bez `go` (vstup z vyhledávání, vložený rámeček, stažení) zůstává jak je.
- `Track::event('order_created', …, ['kind' => 'home'])`, ať trychtýř rozliší cestu.

## 4. Testy, dokumentace, nasazení

- Nové testy: `PreSliceQuoteTest` (vzorec, konfigurace), `FarmQuoteFlowTest` (stav s cenou v `awaiting_choices`;
  změna volby mění cenu bez řezu; platba kreditem i kartou hosta z `awaiting_choices` → `uploaded` + job; po řezu
  `queued` se slíbenou cenou a `sliced_total`; dražší řez nad prahem → čeká, schválení → `queued`; selhání řezu →
  `failed` + peníze zpět; sošky pásmo), `HomeFileToOrderTest` (go=1).
- Projdi `FarmSliceOnDemandTest`, `FarmOrderPageTest`, `GuestCheckoutTest`, `FarmBigModelTest` – co se změnilo
  záměrně, uprav; co padá nečekaně, oprav kód.
- Dokumentace: nový oddíl docs/AN.md §27 „Cena před řezem, řez po zaplacení“ (co, proč, čísla z §1, přepínač,
  práh, jak obsluha schvaluje) + odkaz z §26.1 a z docs/AO.md §5.
- `npm run build`, `php artisan test` na dotčených sadách, `vendor/bin/pint --test` na změněných souborech.
- **Nenasazovat, nepushovat na server; commit do větve `feature/preslice-quote`, push na origin.** Nasazení udělá
  koordinační session na Romanovo slovo.
