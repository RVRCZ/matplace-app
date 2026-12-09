# AF · Web očima návštěvníka – kolo 2: stránka nástroje, katalog a fotkové nástroje na telefonu (session 3, 17. 10. 2026)

Zadání: `docs/prompts/web-kolo2.md` (body 1, 6, 8 z `docs/Z.md` §4 a nálezy N9, N10, N14 – část nástroje, N15;
doplněk §7 od Romana „jde o uživatelský komfort“). Větev `feature/web-round2`, worktree `C:\matplace-edit-wt`.
Kalkulaci, cookie lištu, menu, blog a přesměrování dělala řídící session (commit d587877, v této větvi sloučeno).

## 1. Stránka nástroje na telefonu (N1, N14) – jedna šablona pro všechny nástroje

`resources/views/tools/page.blade.php` má nově tři části: **hlavičku** (`#tool-head`: zpět na Nástroje, `h1`,
věta `#tool-lead`, štítek „ověřeno tiskem“), **panel** s kroky (`#tool-panel`) a **jeviště** (`#tool-stage`:
prohlížeč, stavový řádek, karta akce).

- **Pod `lg` (telefon a tablet na výšku):** pořadí hlavička → prohlížeč → karta akce → kroky (CSS `order-1/2/3`).
  Prohlížeč má výšku 46 vh (388 px na iPhonu 390 × 844, dřív 55 vh), takže na první obrazovce je název, věta, model,
  rozměry i tlačítko Pokračovat (tabulka v §5).
- **Na `lg` a výš (od 5. 12. 2026 obráceně, docs/AN.md §29):** mřížka jeviště + 340 px, jeviště přes oba řádky vlevo, hlavička a panel vpravo
  (`lg:grid-rows-[auto_1fr]`, `lg:row-span-2`, sticky jako dřív). Snímky `*-1366-*` jsou totožné s produkcí.
  V DOM zůstává panel před jevištěm, takže klávesnice prochází formulář před tlačítky jako dřív.
- **Tlačítko „Pohled“** (rozhodnutí): pod `lg` je celá lišta prohlížeče (3D, Shora, Zepředu, Ze strany, Zespodu,
  pohledy nástroje jako Celek/Díl, Rozložit, Přizpůsobit, Rentgen, Podložka) schovaná pod jedním tlačítkem
  `#tool-view-toggle` vlevo nahoře. Klepnutí ji rozbalí pod sebou (`#tool-viewbar[data-open]`), druhé klepnutí ji
  zase sbalí; po výběru pohledu zůstává otevřená, aby šlo pohledy přepínat za sebou. Rozbalená lišta na telefonu
  ukazuje u Přizpůsobit/Rentgen/Podložka i slova (dřív jen ikony, které nikdo nečetl). Proč ne vodorovně rolovací
  lišta: osm tlačítek přes model by zůstalo, a to byl ten dojem „nástroj pro odborníky“ (N1).
- **Odstavec pod stavovým řádkem** (např. QR: „Kód má 33 × 33 polí…“, lampa: co potřebuje) je na telefonu skrytý;
  řádky s čísly (Vnitřní rozměry, buňka) zůstávají. Řeší to CSS nad značkami, které píše `param.ts`
  (`#param-dims > div.text-muted`), `param.ts` se kvůli tomu neměnil.
- **Karta akce na telefonu:** Stáhnout a Pokračovat se dělí o šířku karty, hlavní akce vpravo pod palcem. Jedna
  oranžová akce na obrazovce platí dál (test počítá `btn-primary` na každé stránce).
- **Mezery:** mřížka stránky má mezi hlavičkou, jevištěm a panelem 12 px (`gap-3`), stejně jako karty jeviště a
  kroky panelu (`mt-3`); dřív 16 px mezi jevištěm a panelem.
- **Fotkové nástroje** (reliéf a litofánie, busta, mazlíček) ukazují místo prázdného prohlížeče **ukázkový výtisk**
  (fotka karty z `public/img/tools/<nástroj>-800.*`, `tools.picture`) a větu „Nahrajte fotku, model uvidíte asi za
  minutu“ (reliéf) nebo „…za 1 až 3 minuty“ (busta, mazlíček). Nástroj to zapne parametrem `sample` šablony; první
  model ukázku skryje (`Stage.show`), tečkové logo při generování také. Papel portrét ukazuje od začátku ukázkový
  model (param), tam ukázka není potřeba.

## 2. Katalog `/tools` na telefonu (N6)

**Rozhodnutí: kompaktní řádky, ne dva sloupce.** Na 390 px by dva sloupce daly kartu 171 px širokou: fotka
114 px vysoká, název na 2–3 řádky a popis by se nevešel, takže by člověk vybíral jen podle fotky a krátkého názvu
(„SVG do STL“, „Díly podle barev z 3MF“ nic neřeknou bez věty). Řádek (fotka 96 px vlevo, vpravo název a nejvýš dva
řádky popisu, šipka) nese slova a na první obrazovku se vejde nadpis, hledání, chipy, první sekce a 4–6 nástrojů.

- **Sekce podle kategorie, sbalené s počtem** („Obrázky a loga · 28“), první otevřená. Nástroj je v každé
  kategorii, kterou má (stejně jako ho filtrují chipy), takže počet u sekce = počet, který ukáže chip. Hledání
  ukáže nástroj jen jednou (v první sekci, kde se najde), otevře sekce s výsledky a počty přepíše na nalezené; po
  smazání hledání se sekce vrátí, jak je měl návštěvník otevřené.
- **Chipy v jednom vodorovně rolovacím řádku** (dřív 3 řádky), hledání zůstává nahoře.
- **Popis na dva řádky**, ne jeden: na jeden řádek se při 390 px vešla tři slova („Z SVG, jednoduchého…“), což
  říká méně než nic. Dva řádky už nesou smysl věty a řádek je pořád nižší než fotka + název velké karty.
- **Na `lg` beze změny:** dvě vstupní karty (Mám soubor / Chci něco vytvořit) a sekce podle záměru s velkými
  kartami ve třech sloupcích. Telefonní seznam je samostatný blok `lg:hidden`, velké karty `hidden lg:block`
  (obrázky ve skrytém bloku se líně nenačítají). Hlavní stránka používá velkou kartu dál (`tools/card.blade.php`
  se neměnil); řádek je `tools/card_row.blade.php`.
- Výška `/tools` na telefonu: **23 656 px → 3 738 px** (z 27 obrazovek na 4,5, se zavřenými sekcemi).

## 3. Fotkové nástroje (N8, N9, N10)

- **Po dokončení modelu** na `< lg` stránka odskroluje na jeviště (model + rozměry + Pokračovat;
  `Stage.revealResult()`), na `lg` jako dřív na poslední krok panelu. Ověřeno lokálně na reliéfu
  (`relief-390-cs-done.webp`: po 40 s je nahoře model, řádek rozměrů a Pokračovat).
- **Po klepnutí na Vytvořit** (busta, mazlíček, reliéf) na `< lg` hned odskroluje na prohlížeč s tečkovým logem
  (`Stage.revealStage()`, `block: 'start'`), aby bylo vidět, že se něco děje (§7.3).
- **Busta neslibuje kalkulaci**: „Hotovo. Model je v náhledu, cenu ukáže tlačítko Pokračovat.“ (dřív „Hotovo,
  otevírám kalkulaci…“ a nic se neotevřelo).
- **Časy pravdivě:** reliéf „trvá to asi minutu“ (dřív „pár vteřin“, i v SEO popisu a návodu
  `tools_seo/relief.php`, a věta stránky „a hned uvidíte model“ → „asi za minutu“), busta „obvykle 1 až 3 minuty“
  (dřív „asi minutu“), čekání busty „1 až 3 minuty, můžete odejít a vrátit se odkazem“, karta busty v katalogu
  „za 1 až 3 minuty“.
- **Před nahráním nad tlačítkem:** busta a mazlíček mají nad tlačítkem souhlas (zaškrtávátko s červeným rámečkem
  zůstává), pod ním „Zdarma 1 model denně bez účtu, 3 s účtem. Model vzniká 1 až 3 minuty.“ (dřív malým písmem pod
  tlačítkem); reliéf „Zdarma a bez registrace. Model vzniká asi minutu.“
- **Po vyčerpání limitu** má hláška odkaz „Založit účet zdarma“ (jen nepřihlášenému; registrace se vrátí na stránku
  nástroje přes `url.intended`). Denní maximum serveru (`global_limit`) odkaz nemá, účet by nepomohl.
- **Velikost fotky v prohlížeči** (`resources/js/calc/photo.ts`): fotka nad 2 000 px na delší straně se před
  odesláním zmenší na canvasu (otočená podle EXIF, bílé pod průhlednou PNG, JPEG 92 %); malá a lehká fotka (do
  3 MB) jde beze změny. Teprve potom kontrola limitu a vlastní hláška „Fotka je větší než 15 MB, zmenšete ji
  prosím.“ (reliéf 15 MB, busta a mazlíček 12 MB – limit serveru `GenerationController`, neměnil jsem ho kvůli
  dodavateli generování). Limit je napsaný u pole („JPG, PNG nebo WebP do 15 MB. Velkou fotku z telefonu před
  odesláním zmenšíme.“). Co prohlížeč neumí nakreslit (HEIC ve Windows), jde, jak je, a rozhodne server.
- **Server mluví jazykem stránky:** `ReliefGenerator::messages()` a `GenerationController::photoMessages()` dávají
  validaci vlastní texty (`max`, `uploaded`, `mimes`/`image`), takže `422` nikdy nenese „The photo field must not be
  greater than 15360 kilobytes.“ `figure.ts` teď hlášku `422` ukáže (dřív ji schoval za „nepovedlo se“).

## 4. Prázdný povinný text (N15)

Když je povinný text (cedulka, jmenovka, QR…) prázdný, `param.ts` zavolá `stage.stale(true)` (jediný řádek v
`param.ts`): prohlížeč, stavový řádek a řádky rozměrů zešednou (`#tool-stage[data-stale]`, 35 % a odbarvení),
Stáhnout i Pokračovat jsou vypnuté a zůstává červená hláška „Napište text.“ Po napsání textu se vše vrátí.
Snímek `sign-390-cs-empty.webp` (zároveň ukazuje rozbalený „Pohled“).

## 5. Co je na první obrazovce – před (produkce 17. 10.) a po (větev, lokálně)

Měřeno skriptem `scripts/review_round2.mjs` (§8), cookie volba udělaná (cookie lištu řešila řídící session),
„vidět“ = celý prvek v okně 390 × 844 / 1366 × 768. Cena na stránce nástroje už od 16. 10. není (ukáže se až v
kalkulaci), proto sloupec „tlačítko“ = Pokračovat.

| stránka, 390 px | název před → po | věta před → po | Pokračovat před → po | prohlížeč před → po | snímky |
|---|---|---|---|---|---|
| `/tools/qr` cs, en | ne → **ano** | ne → **ano** | ano → ano | 464 → 388 px, 5 tlačítek + 3 ikony → 1 „Pohled“ | `before/qr-390-cs-1`, `qr-390-cs-1` |
| `/tools/sign` cs, en | ne → **ano** | ne → **ano** | ano → ano | 464 → 388 px | `sign-390-*` |
| `/tools/box` cs, en | ne → **ano** | ne → **ano** | ano → ano | 464 → 388 px | `box-390-*` |
| `/tools/figure` cs, en | ano (pod prázdným prohlížečem) → **ano, nahoře** | ne → **ano** | ano → ano | prázdný „Model a cena“ → **ukázka busty + „Přidat fotky“** | `figure-390-*` |
| `/tools/pet-figurine` cs | (nefoceno) → ano | → ano | → ano | → ukázka + „Přidat fotky“ | `pet-figurine-390-*` |
| `/tools/relief` cs, en | ano (pod prázdným prohlížečem) → **ano, nahoře** | ne → **ano** | ano → ano | prázdný → **ukázka litofánie** | `relief-390-*` |
| `/tools` cs, en | ano → ano | – | – | první nástroj: 0 → **6 řádků**; výška 23 656 → **3 738 px** | `tools-390-*` |

Na 1366 px: všechny stránky beze změny (název, věta, Pokračovat, 5 pohledů + 3 ikony vidět před i po; `/tools`
3 karty v řadě). U busty, mazlíčka a reliéfu je navíc ukázka místo prázdné plochy.

## 6. Doplněk §7 (Roman, 17. 10.): busta a mazlíček

1. **Fotky rovnou v prázdném prohlížeči** (`tools/_figure_drop.blade.php`, sekce `viewer-drop` šablony): přes ukázku
   výtisku velká plocha „Přidat fotky“ (klepnutí, přetažení). Klepnutí otevře **tentýž `input`** jako panel: nejdřív
   fotku zepředu, potom volné strany (zleva, zezadu, zprava); přetažení více fotek je rozdělí stejně. Vybrané fotky
   se v ploše ukážou jako náhledy s popiskem strany a nadpis se změní na „Přidat další stranu“; náhledy a tlačítka
   odebrání v panelu zůstávají a vše je propojené. Po vytvoření modelu plochu nahradí prohlížeč. Na telefonu
   `accept="image/*"` nabídne systém fotoaparát i galerii; `capture` jsem nepřidal, protože by na Androidu galerii
   zavřel (lidé mají fotku psa většinou už vyfocenou). Snímky `figure-390-cs-photo.webp`, `pet-figurine-390-cs-1.webp`.
2. **Mazlíček bez podstavce** (`none`): `PedestalChanger::PET_TYPES` (validace generování i výměny podstavce ho
   berou odtud), `pet_kind.stand` (spodek seříznutý rovinou o `min(1, max(0,3; 1,2 % velikosti))` mm, tedy nejvýš
   1 mm, jedno uzavřené těleso, `base_mm` = otisk tlapek), volba na stránce (podstavce teď 2 × 2), u ní varování
   „Tiskne se s podpěrami a snáz se převrhne.“, jméno a věnování se bez podstavce schovají; nápověda podstavce
   přepsaná (už neříká „stojí vždy na podstavci“). Miniatura zůstává jen na kulatém. Test
   `PetFigurineTest::test_without_a_base_the_figure_stands_on_its_own_paws_cut_flat` (vodotěsné, 1 těleso, 80 mm,
   řez ≤ 1 mm, všechny 4 chodidla v jedné rovině).
3. **Po „Vytvořit“ odskrolovat** na prohlížeč s tečkovým logem, po dokončení na prohlížeč a kartu akce (§3).

## 7. Testy

- `ToolPageTest` (nové): `test_on_a_phone_the_name_and_the_sentence_come_before_the_model_and_the_bar_folds`
  (h1 → věta → prohlížeč → karta akce v HTML, `order-1/2/3`, tlačítko Pohled), `test_a_photo_tool_shows_a_printed_
  piece_and_says_time_and_size_before_the_upload` (ukázka, věta o čase, limit u pole, „Přidat fotky“ a limit před
  tlačítkem u busty a mazlíčka, žádné „pár vteřin“ ani „otevírám kalkulaci“), `test_the_catalogue_on_a_phone_folds_
  the_categories_with_their_counts` (počet = řádky = nástroje s kategorií, první otevřená, chipy v řádku, lg 3
  sloupce), `test_a_photo_over_the_limit_is_refused_in_the_visitors_language` (422 nese „Fotka je větší než 15 MB…“,
  ne „must not be greater“/„kilobytes“; soubor, který není fotka).
- `PetFigurineTest`: nový test bez podstavce; `test_the_page_shows_…` teď čeká volbu `none` právě jednou.
- Výsledky běhu a `pint`, `tsc`, `build`: §9.

## 8. Skript na snímky

`scripts/review_round2.mjs` (v repu, bez balíčků: Chrome přes DevTools protokol a vestavěný WebSocket Node 22).
Na každou stránku čerstvý headless Chrome s prázdným profilem, iPhone 390 × 844 (2×, dotyk) nebo 1366 × 768,
`Accept-Language` podle jazyka, cookie `consent=a0m0` (`--bar` ji vynechá), po načtení čeká `--wait` ms, pak volitelný
skript `--then` (např. vložení fotky a klepnutí na Vytvořit) a znovu čeká. Zapíše webp první obrazovky
(`<stránka>-<šířka>-<jazyk>-<suffix>.webp`, `--full` i celou stránku) a do `facts.json` co je vidět. **User agent
obsahuje „HeadlessChrome“, takže naše statistiky běh počítají jako robota** (`App\Support\Bots`), ne jako lidi –
kolo 1 nafouklo návštěvy 13. 10.

    node scripts/review_round2.mjs --base=https://matplace.com --out=docs/img/web-round2/before
    node scripts/review_round2.mjs --base=http://127.0.0.1:8013 --pages=relief --langs=cs --widths=390 --suffix=done --wait=45000 --then="…"

Snímky: `docs/img/web-round2/before/` (produkce před změnou), `docs/img/web-round2/` (po), každý ≤ 90 kB.

## 9. Stav, co je neověřené, co zbývá

- Stav a čísla testů: viz zpráva řídící session a poslední commit větve.
- **Neověřeno:** skutečné generování busty a mazlíčka (lokálně bez klíče generátoru; plocha „Přidat fotky“,
  náhledy a zmenšení fotky ověřeny jen do odeslání), zmenšení skutečné 12 MB fotky z telefonu (HEIC/EXIF z iPhonu),
  tisk mazlíčka bez podstavce (řez je ověřený na tvaru stolu ze 4 nohou, ne na zvířeti), rychlost na mobilních
  datech. Na produkci po nasazení: `/tools/pet-figurine` s volbou Bez podstavce na jedné fotce a busta z telefonu.
- Papel a filament art nahrávají fotku přes `artwork.ts`/`param.ts` (cizí soubory): tam zmenšení před odesláním
  není, jejich limity a hlášky jsem neměnil.
- `param.blade.php`: tip pod kartou akce („Kratší odkaz znamená větší pole…“) zůstává i na telefonu, je až pod
  tlačítky, první obrazovku nezabírá.

## 10. Hranatý styl a výška podstavce (busta a postava)

Details in docs/X.md §9. For the bust and the whole figure: the page has a step "Styl" (smooth, the default, or faceted; the field `style`
is stored only when it is `lowpoly`) with the slider "Hrubost" (`faces`); the figure is collapsed to about that many triangles
**after** the chest cut (so the cut stays flat) and **before** `source.stl` is written; a bust that is cut again from `source_full.stl`
is collapsed again with the stored goal. The base and the name are smooth, the print is gold/black/gold (`auto_palette_lowpoly`), no texture is
asked of the generator, and the coloured GLB and the colouring link are not offered. Limits: one body, volume within 3 %, else smooth with
`lowpoly_error`. The slider "Výška podstavce" works for every base but `cut` (`pedestal_h`); the height of the model is the figure's and the base is
added. Note keys: `lowpoly_faces`, `pedestal_h_mm`, `pedestal_auto_mm`, `base_grown_for_stability`, `footprint_mm`.

## 11. A whole figure stands on its feet; the oval base (9 Dec 2026, branch fix/figure-base-overlap)

The owner, 9 Dec 2026: a customer's sitting puppy (figure tool, kind `figure`, hexagon, generation token `wonhg9t31dpp`, request 508,
96 x 110 x 66 mm) showed only the white tips of its paws above the base. Cause: a whole figure went through the seat of a **bust**.
`seat_of` puts the top of the base where the section of the body reaches half of its widest in the lowest 35 % (for a bust the end
of the chest, so that a hanging hand does not decide it); under a sitting puppy that is the rump, well above the paws. On top of it
the base reached 3.5 % of the size into the figure (`max(2.0, 0.035 x size)`, 3.9 mm at 110 mm), the joint a generated chest needs.
Measured on the old code: a synthetic sitting puppy at 110 mm had its paws 6.5 mm in the base (of 9 mm), a dachshund at 80 mm lost its
legs to the belly (12.2 mm), a table tennis player from a photo his shoes (11.8 mm on the plaque), a batter 4.4 mm.

**The rule (`extras.seat = "feet"`, `mesh_tool.feet_seat`).** `GenerateModel` sends it for `kind = figure` (also a person made on the
trophy page from a photo, and the faceted style), `PedestalChanger::change` ("Změnit jen podstavec a jméno") for a request of
`kind = figure`. Then:
- the top of the base is at the **lowest point of the figure** plus the joint; the centre and radius stay those of `seat_of` (the base
  sits under the weight as before), and the radius grows to hold every foot that touches the ground (plus 2 % of the size, 1.5 mm at
  least), even past the "never wider than 55 % of the figure" cap: a foot beside the base would hang down beside it;
- the joint is the pet's (`pet_kind.stand` `sink`): **`max(1.0, 0.015 x size)`** (1.2 mm at 80 mm, 1.65 mm at 110 mm). Chosen over
  the trophy's 0.8 % (`seat = bottom`, 3 Dec 2026, "boty zabořené do podstavce") because that one is for ready-made statuettes with a
  flat sole; a generated paw or shoe is rounded, and 1.5 % is what joins the pet's paws in production since October. Where the
  section of the figure at that depth is under `(0.05 x size)^2` (16 mm2 at 80 mm: a single toe, a tip), the joint goes deeper in
  0.25 mm steps until it is, never past the old 3.5 % (`FEET_*` constants);
- `clean_level` (the cut of a generated chest's torn end, up to 8 % of the height) is not run: toes read as a torn edge to it;
- the stability rule, the base heights and the bust are untouched. A bust's own styles (classic*, socle, antique, cut) ignore the word.
- Report keys (in the file's millimetres): `seat: feet`, `overlap_mm`, `contact_mm2`; stored in the request's `description` (figure)
  and in a changed file's `tool_params`.

After (same meshes): the puppy 1.6 mm (of 9 mm paws), the dachshund 1.2 mm, the table tennis player 1.6 mm, the batter 1.7 mm; all one
closed body; a bust on round or classic gives the same file as before. Pictures and the script: `C:\tmp\figure_base\`.

Not changed: pets (`kind = pet`, `pet_kind.stand`, already this rule), the trophy page's statuettes (`seat = bottom`), busts
(`kind = bust`, no word). Models made before keep their base until it is changed ("Změnit jen podstavec a jméno" makes it anew with
the rule, from `source.stl`).

**The oval base (`pedestal = oval`, `PedestalChanger::TYPES`).** The pet's oval offered for a bust and a whole figure too (radio
"Oválný" / "Oval" / "Ovalado" after "Kulatý", the select of the change dialog, the validation of `/api/generate` and
`/api/files/{uuid}/pedestal` through `BustStyles::allowed`). Built in `pedestal_mesh` like the round and the hexagon (`stepped`: a foot
and a tier, the top a plain core in the figure, the same joint). Its half axes (`oval_axes`): the oval holds every foot in the lowest
12 % of the figure (grown by the factor that brings the farthest foot inside: an oval only as wide and deep as the feet cut the
corners of their box) with the pet's rim (4 % of the size, 2.5 mm at least); neither half axis is under the stability rule's half
side (`stab_side / 2`: the reach of the centre of mass plus its margin, and 0.195 x the height), the long one lies along the wider
footprint (across the front, X, when the two are within 10 %: then the figure's wider side), at least 1.2 times the short one.
Like round and hexagon it carries no name (not in `NAMED`; a name typed switches a figure to the plaque as before), and under a trophy it
is not one of the lettered plinths (`TROPHY_LINED`; `TrophyMaker` has its own list and was not changed). Report key `oval_mm`
[width, depth]. Measured: the sitting puppy 67 x 94 mm (round 92 x 92), the dachshund 37 x 80 mm, the batter 97 x 50 mm.

Tests: `tests/Feature/FigureBaseOverlapTest.php` (real Python: the paws stand in the base by the joint only for round, hexagon,
square, plaque and oval, one closed body; without the word the old seat swallows them; a bust's socle gives the identical file with
or without the word and the round base under a bust keeps at least 3.5 %; a tip on the ground is joined deeper but never past 3.5 %;
the oval along the long side, one body, the shorter side at least 35 % of the height; the figure tool sends the seat, offers the
oval in three languages, the change of base keeps the rule, a bust's request has no `overlap_mm`).
**Not verified:** the customer's own model (on production only), a print of the shallower joint (its strength is the pet's, which
prints), the look of the oval in the browser viewer (the viewer draws the STL it gets).
