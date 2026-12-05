# Společný vzor pěti nejčastějších cest (Roman, 1. 12. 2026: „Sjednotit. Pro tyto a pak mrkneme na další tools.“)

Pět věcí, pro které k nám lidé chodí nejčastěji: **klíčenka / přívěsek, busta, mazlíček, náhradní díl, soubor
z Printables nebo jiného katalogu.** Každá cesta vznikla zvlášť a liší se v tom, co zákazník vidí a kam klikne.
Od teď mají všechny stejný tvar stránky a stejné ovládání. Vzorem je **stránka busty** (`/tools/figure`): okno
s fotkami, dlaždice, cena pod posuvníkem, jedno tlačítko do zakázky.

## 1. Pět kroků, vždy ve stejném pořadí

1. **Vstup** jedním oknem jako u busty (`resources/views/tools/_figure_drop.blade.php`): fotky, soubor nebo věta;
   jméno a přání jen tam, kde dávají smysl. U fotek nápověda, k čemu která je (busta: „čelem“, „z boku“; díl:
   „samotný díl“, „kam patří“, „vedle pravítka“). Nejvýš tři fotky, žádná povinná navíc.
2. **Náhled** uprostřed, stejný prohlížeč (`resources/js/calc/viewer.ts`); po každé změně se překreslí sám,
   bez tlačítka „použít“. Na telefonu je náhled nahoře a při volbě barev přišpendlený (`data-pin`, docs/AO.md §5).
3. **Tři až pět velkých dlaždic** v tomhle pořadí: **jak to vypadá → velikost → barvy.** Dlaždice jako u busty
   (styl, podstavec), posuvník jen na rozměr; posuvníky s čísly jen tam, kde jde o rozměry dílu. Všechno ostatní
   (kvalita, pevnost, podpěry, jednotky…) pod jedno rozbalení „Další nastavení“, sbalené.
4. **Cena hned** pod dlaždicemi a **jedno tlačítko „Objednat za X Kč“.** Cena se mění s velikostí a volbami bez
   přepočtu na stisk. Odkud se bere: busta a mazlíček pevná pásma (`StatuePrice`, `_statue_price.blade.php`);
   klíčenka pásma podle velikosti stejným mechanismem (nastavení v administraci farmy, jako `statue_prices`);
   klíčenka: nastavení `charm_prices` (prázdné, dokud ho admin nevyplní; pak platí cena pásma, jinak vypočtená, docs/P.md §14b);
   náhradní díl a soubor závazná cena před řezem (staví session 5a, viz §3). Dokud cena před řezem není, ukazuje
   stránka dílu a souboru pásmo nebo rozpětí z odhadu, nikdy „cenu spočítáme po stisku“.
5. **Telefon**: lišta dole s cenou a tlačítkem (vzor `#farm-price-bar` na stránce zakázky, docs/AO.md §5; cena v liště jednou, docs/AN.md §29.3), náhled
   nahoře, zbytek roluje pod ním. Po zaplacení všude stejná stránka zakázky (přišpendlený model, průběh tisku).

## 2. Slova a chování, která jsou všude stejná

- Tlačítko: **„Objednat za X Kč“** (`param.go.buy`), když je cena známá; jinak **„Pokračovat“** (`param.go.order`; docs/AN.md §29.3). Pod ním
  stejná věta: „Zatím nic neobjednáváte ani neplatíte…“ (`param.go.hint.order`, docs/AN.md §26.2).
- Z nástroje rovnou do zakázky (`NextStep::direct`, `Stage.leave`), žádná stránka kalkulace mezi tím. Zakázka
  převezme čekající zakázku téhož návrhu (AN.md §26.2 „žádná hromada čekajících zakázek“).
- Zpět z zakázky „Upravit tvar a rozměry“ vede na stránku nástroje s původními volbami.
- Když stroj (AI, generátor, řez) něco nezvládne, stránka to řekne hned a nabídne dvě cesty, které nikoho nestojí
  čas: nahrát vlastní model, nebo nechat e-mail „dáme vědět, až to půjde“. **Žádný slib, že se ozve člověk**
  (Roman, 1. 12.: návrháře nemá a času málo). E-maily jdou do streamu aktivity v administraci.
- Nic není povinné navíc: jméno, přání, druhá fotka jsou vždy volitelné. Co stránka potřebuje a nemá, řekne šedě
  pod tlačítkem, ne až po stisku (vzor `payBlocker`/`say` na stránce zakázky).
- Texty ve třech jazycích (cs/en/es), stejné klíče pro stejné věci (`param.go.*`, `figure.price.*`).

## 3. Kdo co staví (1. 12. 2026)

| Cesta | Session | Co podle vzoru |
|---|---|---|
| Busta, mazlíček | hotovo | referenční; jen sladit název tlačítka na „Objednat za X Kč“, až bude cena všude |
| Klíčenka / přívěsek (`/tools/charm`) | 45 (feature/keychain-merge) | vstup obrázek nebo věta; dlaždice tvar → očko → velikost; cena pásmem podle velikosti; rovnou do zakázky |
| Náhradní díl (AI návrhář, OpenSCAD) | b8 (feature/ai-designer) | vstup až tři fotky s nápovědou + věta; AI si po první fotce řekne o 2–3 rozměry s předvyplněným odhadem; posuvníky rozměrů; cena hned (před řezem); rovnou do zakázky; když nezvládne, dvě cesty z §2. **Postaveno** (`/tools/part`, kolo 2), viz docs/AV.md §8 |
| Soubor z Printables (hlavní strana, „Cena ze souboru“) | 5a (tato) | soubor jde rovnou do zakázky bez kalkulace; závazná cena před řezem; řez až po zaplacení (docs: paměť project_preslice_quote) |

Sdílené kusy (blok ceny, tlačítko, lišta) teď každá session bere z busty tak, jak jsou; sjednocení do jednoho
include udělá 5a spolu s cenou před řezem, aby se tři session nepotkaly v jednom souboru.

## 4. Čeho se vyvarovat

- Dlouhý formulář místo dlaždic; povinná pole, která zákazník nečeká; cena až po stisku; druhá stránka mezi
  nástrojem a zakázkou; slib člověka.
- Jiný prohlížeč, jiné okno pro fotky, jiná lišta na telefonu. Když něco chybí, rozšířit společný kus, ne psát nový.
