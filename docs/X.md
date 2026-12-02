# X: figurka mazlíčka z fotky (`/tools/pet-figurine`)

Větev `feature/pet-figurine` (z `main` 80aab4c, 10. 10. 2026), zadání `docs/prompts/figurka-mazlicek.md`. Nový nástroj
nad stávající figurkou z fotky: stejný modul stránky (`figure.ts`), stejná cesta generování (`POST /api/generate`,
`GenerateModel`, Tripo), ale se styly, podstavci a kontrolou tisknutelnosti pro zvíře. Busta a figurka se chovají jako
dřív (`FigureToolTest` zelený bez změny asercí). Bez migrace, bez nového balíčku.

## 1. Co jsem zjistil o Tripu (krok 1 zadání)

- **`style` u generování modelu ve V3 není.** Dokumentace V3 (developers.tripo3d.com, migrační příručka V2→V3) ho zná
  jen u dodatečné stylizace `/v3/models/stylize` (lego, voxel, voronoi, minecraft, keyring, fridge_magnet, keycap).
  Naostro: `image-to-model` se `style: "object:clay"` API přijme, **naúčtuje 25 kreditů místo 20**, do uloženého vstupu
  úlohy ho nezapíše a model vyjde stejný jako bez něj. Nepoužitelné.
- **Kreslená jde dvěma kroky Tripa**: `POST /v3/generation/image-to-image` (model `seedream_v5`, 5 kreditů, asi 40 s)
  překreslí fotku na obrázek hračkové figurky, z něj `image-to-model` postaví model. Vyzkoušeno na labradorovi, dvou
  kočkách a jezevčíkovi: hladké tvary, velká hlava, silné nohy, nejtenčí místo 2,5 až 5,3 mm při 80 mm. Póza se může
  lišit (kočka focená z boku vyšla čelem). Fotka jde jen k Tripu.
- **`enable_image_autofix` u zvířat pomáhá**, nechávám zapnuté. Jezevčík na vodítku před záhonem: s autofixem zmizelo
  vodítko, tělo je plné, nejtenčí místo 3,0 mm; bez něj trčí z hlavy tyč vodítka a nejtenčí místo je 1,0 mm.
- **Realistická** vyšla u labradora dobře: jedno těleso, po naší normalizaci vodotěsné za 10 s, 221 tisíc trojúhelníků.
  Nohy mají asi 3,5 mm, konec ocasu 1,5 mm (při 80 mm).

### Kredity na jedno generování (1 kredit = 0,01 $)

| styl | úlohy Tripa | geometrie | kreditů | cena |
|---|---|---|---|---|
| Realistická | image-to-model (s více fotkami multiview-to-model) | podle produkce: `detailed` | 40 | 0,40 $ |
| Miniatura na stůl | image-to-model | `standard` | 20 | 0,20 $ |
| Kreslená | image-to-image + image-to-model | `standard` | 5 + 20 = 25 | 0,25 $ |

Miniatura a kreslená se stejně vyhlazují, jemná srst by se u nich ztratila, proto `standard`. Změna podstavce nebo
jména po vytvoření je zdarma (naše geometrie). Kredity úlohy jsou v `generation_requests.cost_cents` (u kreslené
součet obou úloh). Přehled nákladů v administraci počítal každé volání Tripa paušálem 0,40 $; přidal jsem do
`config/ai.php` ceny `tripo-image` (0,05 $) a `tripo-standard` (0,20 $) a `TripoGenerator` zapisuje každou úlohu pod
jejím jménem, takže kreslená se nepočítá jako 0,80 $. Vedlejší účinek: i busta a figurka by se při
`TRIPO_GEOMETRY_QUALITY=standard` zapisovaly za 0,20 $ místo 0,40 $, což odpovídá skutečnosti.

### Zkoušky naostro: 11 úloh, 185 kreditů (zůstatek 8330 → 8145)

| # | co | proč | kreditů | výsledek |
|---|---|---|---|---|
| 1 | labrador, `style: object:clay` | přijme API styl? | 25 | přijme, účtuje 5 navíc, model stejný |
| 2 | labrador, standard, autofix | srovnání k 1, realistická | 20 | dobrý model, tenký konec ocasu |
| 3 | jezevčík, autofix zapnutý | autofix s/bez | 20 | vodítko pryč, plné tělo |
| 4 | jezevčík, autofix vypnutý | autofix s/bez | 20 | vodítko jako tyč, hubené tělo |
| 5 | labrador → kreslený obrázek | jde kreslená přes image-to-image? | 5 | čistý návrh figurky |
| 6 | model z obrázku 5 | | 20 | hladký, silné nohy, 127 tis. trojúhelníků |
| 7, 8 | šedá kočka → obrázek → model | není to náhoda jedné fotky? | 25 | dobrá, nejtenčí místo 4,3 mm |
| 9, 10 | kočka z fotky CC0 → obrázek → model | obrázek karty nástroje | 25 | dobrá, 5,3 mm; je na kartě |
| 11 | jezevčík, kreslená **přes stránku** | celá cesta naostro: fronta, dva kroky, mazání fotky | 25 | 135 s, 5 mm, změna podstavce 15 s |

Fotky ke zkouškám jsou z Wikimedia Commons (labrador CC BY-SA 3.0, jezevčík CC BY 3.0, šedá kočka CC BY-SA 3.0, kočka
„Radhe“ CC0). V repozitáři z nich není nic kromě obrázku karty, který vznikl z fotky CC0.

## 2. Co jsem postavil

**Stránka** `resources/views/tools/pet.blade.php` (trasa `tools.pet`, `/tools/pet-figurine`, `ToolsController::pet`):
`@extends('tools.page', ['tool' => 'pet', 'module' => 'figure'])`, tedy tentýž skript jako u figurky. Kroky:
**Fotka** (tipy pro focení zvířete, hlavní fotka + tři nepovinné strany) → **Styl** (Realistická / Miniatura na stůl /
Kreslená; u miniatury „kolik přidat“ ve třech stupních) → **Podstavec** (velikost 30–250 mm, oválný / kulatý / sokl se
jmenovkou, jméno mazlíčka, kde má jméno být, u soklu druhý řádek, souhlas) → společný krok tisku. Vstupy fotek jsem
vytáhl do `tools/_figure_photos.blade.php`, používá ho i `figure.blade.php` (výstup figurky je stejný).

**`figure.ts`** (jeden soubor pro figurku i mazlíčka; co stránka nemá, skript přeskočí):

- **Adresa figurky**: po spuštění je v adresním řádku `?generation=<token>`. Stránka otevřená touto adresou vyplní
  stejné volby (`generation.options` z `GET /api/generate/{token}`) a ukáže model, jakmile je hotový. Funguje i u
  figurky a busty (přidání, ne změna).
- **Nejtenčí místo**: pod 2,5 mm žluté varování v kroku Styl („Nejtenčí místo (ocas nebo noha) má asi X mm…“), jinak
  klidný řádek, že tisk ho udrží.
- **Změnit jen podstavec a jméno**: tlačítko pod hotovou figurkou, `POST /api/files/{uuid}/pedestal`, bez nového
  generování (figurka bez podstavce se drží vedle souboru jako `source.stl`).
- Důvod odmítnutí fotky: `figure.rejected.<důvod>`, když ho stránka má.

**Server:**

- `GenerationController::store`: `kind` nově i `pet`; `style` (`PET_STYLES`), `roughness` 1–3, `name_side`; podstavec
  mazlíčka z `PedestalChanger::PET_TYPES` (miniatura vždy `round`, cokoli jiného než typ mazlíčka → `oval`).
  `GenerationService::fromPhoto` dostal poslední nepovinný parametr `$more` (styl, hrubost, strana jména) a
  `name_en` „pet figurine“. `describe()` vrací `options`.
- **Posouzení fotky**: `VisionDescriber::moderate($path, $view, 'pet')` přidá k pravidlům obsahu otázku pro zvíře a
  vrací jeden z důvodů `no_animal`, `person`, `several`, `cropped`. Stávající volání (dva parametry) se nezměnila.
- **`GenerateModel`**: u kreslené dvě úlohy za sebou (`description.stage`: `image` → `model`). Překreslený obrázek
  nahradí fotku na disku a maže se s ní. Průběh: obrázek je první třetina. Geometrie `standard` pro miniaturu a
  kreslenou přes `GenerationOptions::$geometryQuality`. Po normalizaci se k požadavku uloží, co nástroj naměřil
  (`thinnest_mm`, `grown_mm`, `base_mm`, `engraved_lines`…).
- `TripoGenerator` a `FakeGenerator` implementují nový kontrakt `ImageRestyler` (`restyle`, `pollImage`).
- `PedestalChanger`: `PET_TYPES`, `PET_NAME_SIDES`, `PET_SAFE_MM`, `petState()` a `changePet()`. `state()` vrací pro
  mazlíčka dál `null`, takže **kalkulace u něj nenabízí měnič podstavce busty** (kalkulaci jsem neměnil).
  `ModelFile::generationInfo()` má nový klíč `pet` (styl, podstavec, jméno, nejtenčí místo, mez).
- `ModelNormalizer::$report`: co nástroj řekl o posledním modelu.
- `ToolGate`: `POST /api/generate` s `kind=pet` se řídí viditelností nástroje `pet`. Skrytý nástroj tak negeneruje ani
  přes API; figurka vedle něj funguje dál.

**Python `engines/python/pet_kind.py`** (nový soubor; do `mesh_tool.py normalize` jen dva háčky za `extras.pet`):

- `thinnest(m)`: nejtenčí nosné místo. Těleso se „otevírá“ koulemi rostoucího průměru; první průměr, při kterém zmizí
  dlouhý kus plného průřezu (desetina figurky, aspoň 6 mm), je odpověď. Špičky uší, konec ocasu na pár milimetrů a
  ploché uši se nepočítají. 1 až 3 s.
- `thicken(m, target, level)`: Miniatura. Znaménková vzdálenost na mřížce 0,35 mm (u větších figurek velikost/240),
  povrch o 0,8 / 1,0 / 1,2 mm vně, lehké rozmazání, marching cubes, Taubin (λ 0,5, μ −0,53, 12 kroků), decimace na
  150 tisíc trojúhelníků. Když je nejtenčí místo i potom pod 2,5 mm, přidá po 0,2 mm až do 1,6 mm. Výsledek je
  vodotěsný a má velikost, o kterou si zákazník řekl.
- `stand(m, kind, extras, target)`: podstavec podle půdorysu tlap. `oval` (zaoblený obdélník kolem tlap), `round`
  (kotouč, Ø aspoň 40 mm), `plaque` (sokl vysoký aspoň 12 mm se jménem a druhým řádkem na boku). Nízké podstavce mají
  4 mm, zkosenou horní hranu a jméno vystouplé 0,6 mm shora na pruhu, o který se podstavec rozšíří. Tlapy se zanoří
  o milimetr. `name_side`: `front` / `right` / `back` / `left`, jinak podél boku dlouhého zvířete a před kompaktním.

**Texty**: `lang/src/pet_figurine.json` → `lang/{cs,en,es}.json` (65 klíčů `pet.*`), `lang/*/tools.php` (název, popis,
akce, hledací slova), `lang/*/toolpage.php` (`section.style`), `lang/*/tools_seo/pet.php` (úvod, 5 kroků, 6 otázek).
`config/tools.php` `pet`. Obrázek karty `public/img/tools/pet-{800.jpg,800.webp,480.webp}`: kreslená kočka z fotky CC0
(„'Radhe' the biggest cat in Worli Fish Market“, Rudolph.A.Furtado, Wikimedia Commons), vykreslená `render_tool.py`.

## 3. Rozhodnutí

1. **Vlastní podstavce místo `PedestalChanger::TYPES`.** Zadání chtělo typy podstavce figurky. Zkusil jsem je na
   skutečném psovi: podstavec figurky se měří kruhem kolem hrudi, u čtyřnohého zvířete vyšel čtverec 80 × 79 mm pod
   psem dlouhým 80 mm. Proto tři vlastní tvary podle půdorysu tlap. Styly busty (sokl, antická, řez) a „bez podstavce“
   mazlíček nenabízí.
2. **Kde je jméno, volí zákazník.** Přední strana modelu z Tripa je strana, ze které se fotilo, ne vždy hlava zvířete.
   Výchozí „Zvolíme sami“ dá jméno podél boku dlouhého zvířete a před kompaktní; když vyjde jinde, změní se to
   tlačítkem „Změnit jen podstavec a jméno“ zdarma.
3. **Kreslená se nabízí, jen když generátor umí překreslit fotku** (`ImageRestyler`). Bez toho na stránce není.
4. **Miniatura roste o 0,8–1,2 mm, ne „uzavřením“.** Čistá dilatace je předvídatelná (noha zesílí o dvojnásobek) a
   s vyhlazením dává hliněný vzhled. Figurka se pak zmenší zpět na zvolenou velikost.
5. **Velikost je nejdelší rozměr výtisku i s podstavcem** (jako u figurky). Kulatý podstavec pod dlouhým psem je širší
   než pes, takže pes vyjde o několik procent menší; stránka to říká u posuvníku.
6. **Fotka se maže i při vypršení času.** Čekání na Tripo má strop 10 minut; dřív po něm fotka zůstala na disku, teď
   se maže jako při každém jiném konci. Platí i pro bustu a figurku. Je to jediná změna jejich chování a je ve
   prospěch soukromí.
7. **Adresa figurky ukazuje původní výsledek generování.** Po změně podstavce vznikne nový soubor; stránka otevřená
   adresou `?generation=` ukáže ten první s původním jménem. Druhé kolo: pamatovat si poslední soubor.

## 4. Co není ověřené

- **Skutečný tisk.** Žádná figurka se netiskla. Mez 2,5 mm je ze zadání; měření je odhad na mřížce (krok 0,3 mm a víc).
- **Posouzení fotky naostro.** Místně není klíč Anthropic, otázku „jedno celé zvíře bez člověka“ hlídá jen test
  s falešným viděním. Po nasazení zkusit fotku psa v náručí a fotku dvou psů.
- **Realistická v `detailed`** přes stránku (40 kreditů): zkoušel jsem `standard`. Cesta je stejná jako u figurky.
- **Čas miniatury na serveru.** Místně 9 až 16 s pro 80 mm, mřížka roste s velikostí jen do 240 kroků, takže 150 mm
  vyjde stejně. Na serveru nezměřeno. Fronta má `retry_after` 90 s: kdyby normalizace trvala déle, úloha by se
  spustila podruhé.
- **Více fotek u zvířat** (multiview): nezkoušeno naostro; zvíře se mezi fotkami hýbe, výsledek může být horší než
  z jedné. Kreslená používá jen hlavní fotku a stránka to říká.
- **Mobil.** Stránku jsem prošel v Chrome bez okna na šířce 1400 px.
- Španělské a anglické texty jsem psal sám.
- `matplace:tool-examples pet --card` kartu nepřekreslí (nástroj nemá ukázky, stejně jako figurka); obrázek karty je
  v repozitáři hotový.

## 5. Testy

`tests/Feature/PetFigurineTest.php` (8 testů, `FakeGenerator`, falešné vidění, klient Tripa nad `Http::fake`): stránka ve třech jazycích bez holých
klíčů a bez kreslené, když generátor neumí překreslovat; `kind=pet`, souhlas, `name_en`, smazaná fotka, jméno jako
geometrie, velikost, `options` pro otevření adresou, miniatura vždy na kotouči; otázka vidění a důvody odmítnutí;
kreslená jako dvě úlohy (5 + 20 kreditů, oba obrázky smazané); klient Tripa: `image-to-image` se `seedream_v5`
a promptem, stažení obrázku, `standard` 20 a `detailed` 40 kreditů, žádný `style`, tři ceny v přehledu nákladů; **miniatura na „zvířeti“ s nohama 1,4 mm**
(`MeshFixtures::tableStl`): realistická řekne pod 2,5 mm, miniatura je nad, vodotěsná, jedno těleso, kotouč aspoň
40 mm, do 20 s; změna podstavce a jména bez nového generování; skrytý nástroj. `FigureToolTest` beze změny zelený.
Celá sada před slitím s `main`: 574 testů, tři červené, žádný z této práce: `ShapeToolsTest` (1) a `HeldShapesTest`
(2) četly `notes.outline` přímo z hlavičky náhledu, kam se od `PreviewMeta` (U.md §8) nevejde od chvíle, kdy mez
hlavičky klesla na 2 kB (commit 7b09f31). Stejné tři testy našla session F na `main` 75c7f70 a řídící session je
zadala session E jako úkol #8 v `docs/prompts/opravy.md`; tahle větev je už opravuje. Všechny testy, které hlavičku `X-Model-Meta` rozebíraly ručně (30 míst v 19 souborech),
teď čtou náhled přes `PreviewMeta::whole`, stejně jako stránka přes `modelMeta()`. Opravuje je commit 0dbe219 v této větvi.
Po slití s `main` 75c7f70: 31 dotčených sad, 217 testů zelených, `tsc` a build čisté. Celou sadu jsem po slití znovu
nepouštěl.

Prohlížeč (Chrome bez okna, místní server): bez fotky a bez souhlasu stránka nepustí dál; miniatura zamkne podstavec
na kulatý a ukáže „kolik přidat“; po spuštění je v adrese `?generation=`; hotová figurka, řádek o nejtenčím místě,
změna podstavce a strany jména, stránka otevřená adresou vyplní styl, podstavec, jméno a velikost. Naostro s Tripem
viz zkouška 11.

## 6. Nasazení (řídící session)

Bez migrace. Build, `view:clear`, `config:cache`, `route:cache` (nová trasa `tools.pet`). Python na serveru potřebuje
jen to, co už má (`scipy`, `scikit-image`, `trimesh`, `manifold3d`; `fast_simplification` pro decimaci, bez něj
zůstane miniatura jemnější). Nástroj po nasazení skrýt v `/admin/tools`, Roman ho zapne po zkoušce.

Ke zkoušce po nasazení: jedna figurka v každém stylu, u miniatury a kreslené zkontrolovat `cost_cents` 20 a 25;
`storage/app/photos/figures` prázdné po dokončení; adresa `?generation=` v jiném prohlížeči; fotka s člověkem.

## 7. Druhé kolo (ne teď)

Dvě zvířata na jednom podstavci, výběr pózy, barevné oči a obojek jako druhá barva (zadání bod 3.7.5). K tomu z této
práce: adresa figurky má ukazovat poslední soubor; náhled překresleného obrázku u kreslené před stavbou modelu (jako
předloha: „vylepšená fotka se ukáže v panelu“), aby zákazník neplatil za model z obrázku, který se mu nelíbí.

## 8. Mazlíček s páníčkem (15 Nov 2026, větev feature/pet-with-owner)

Roman vyfotil psa na vodítku s majitelem za ním; kontrola fotky ho ten den přestala odmítat a čištění ho překreslilo
na samotné zvíře. Teď je na stránce volba: **Jen mazlíček** (výchozí, beze změny) a **Mazlíček s páníčkem**.

> **29 Nov 2026: skryto, dokud není doladěno** (Roman). Přepínač `features.pet_owner` (`FEATURE_PET_OWNER`, výchozí vypnuto):
> obě volby zůstávají ve stránce, ale nejsou vidět, takže jde vždy zvíře samo. Figurka udělaná s páníčkem se otevře, jak byla.
> Zapnutí: `FEATURE_PET_OWNER=true` v `.env` serveru a `php artisan config:cache`.

1. **Volba.** Pole `with_person` (`0`/`1`), dva radio v panelu u fotky a stejné dva v okně v prohlížeči (`figure-drop-owner-*`,
   mimo formulář, vložený skript stránky je drží ve shodě; změna na „s páníčkem“ zruší už odškrtnutý souhlas). Do žádosti
   jde `description.with_person = true` a `consent_kind = person`; adresa figurky vrací `options.with_person = "1"`
   (u samotného zvířete klíč chybí) a `generation.pet.with_person`; uložené volby stránky ho berou jako každé radio.
2. **Kontrola fotky** (`VisionDescriber::moderate($path, 'front', 'pet_owner')`): právě jedno zvíře a právě jeden člověk.
   Důvody: `no_animal`, `no_person`, `several`, `several_people`, `cropped` (ořez člověka i zvířete). Obsahová pravidla
   zůstávají. Stránka má pro `no_person`, `several_people`, `cropped` slova s volbou „Jen mazlíček“ v textu
   (`pet.rejected.owner.*`), pro `no_animal` a `several` slova zvířete.
3. **Čištění** `GenerateModel::CLEAN_PET_OWNER_PROMPT` (jedna fotka, stejná fáze): tutéž osobu a tutéž zvíře beze změny
   (obličej, rysy, výraz, věk, vlasy, oděv, oči; plemeno, kresba srsti, pozice), obě celé, ve stejném postavení k sobě,
   vodítko smí zůstat; pryč pozadí, další lidé, nábytek, předměty. Poučení z `CLEAN_BUST_PROMPT`: nic, co člověk nosí,
   není jmenováno, nejdřív co zůstane, potom co pryč. Test hlídá slova, pořadí a že tam není brýle, klobouk, sako…
4. **Model a podstavec.** Cesta `normalize` je cesta zvířete (`pet`, `solid`, `clean`), ne busty: `cut=bust`, `front=auto`
   a `tidy` se nespustí (hrudník by přeřízl postavu v pase). Podstavec `pet_kind.stand` bere všechny body v nejnižších
   12 % výšky celé postavy: u člověka s psem to jsou podrážky i tlapky, a oválný podstavec je jejich konvexní obal,
   takže nese obojí i mezeru mezi nimi (obal jen tlapek by nechal nohy člověka ve vzduchu; není to tak, protože výška
   se měří z celé postavy, ne ze zvířete). Test `personAndDogStl`: podstavec je širší než 70 mm, jedno těleso,
   vodotěsné. Jméno na podstavci jako u zvířete. Příznak `person` jde do Pythonu jen jako značka v hlášení.
   **Nejtenčí místo** se měří beze změny (vodítko ani prsty nejde z geometrie spolehlivě rozeznat od nohy); upozornění
   pro postavu s člověkem má vlastní větu (`pet.thin.owner`): jmenuje vodítko, ruku, nohu, ocas, radí větší velikost
   a že tenké vodítko jde po tisku odstřihnout. Rada „zvolte miniaturu“ se tam nedává.
   **Styly:** s páníčkem jen realistický (server ho vynutí, stránka ostatní vypne a řekne proč). Miniatura ztluští
   i obličej a kulatý podstavec pod dvěma postavami je zbytečně velký; kreslená by překreslila člověka a podobnost
   by se ztratila (její prompt je psaný pro zvíře). Podstavce: oválný, plinta, žádný; kulatý též (jen se nenabízí jako vynucený).
5. **Souhlas.** S volbou se zobrazí souhlas busty („na fotce jsem já, nebo mám souhlas vyfotografované osoby“) a text
   soukromí (`pet.consent.owner`, `pet.privacy.owner`, včetně věty, že podobu člověka neupravujeme); v panelu i v okně.
6. **Limity a cena:** beze změny (5 kreditů za čisticí obrázek, potom model jako u zvířete).
7. Testy: `tests/Feature/PetWithOwnerTest.php` (8 testů). `FakeGenerator::$restyled` si pamatuje prompty čištění.

Co není ověřené: skutečný výsledek překreslené fotky a vygenerovaného páru (viz zpráva koordinátorovi).

### 8.1 Sokl jako výchozí podstavec, jméno předem (15 Nov 2026, přání Romana)

- Stránka se otevírá s **plintou** (sokl) vybranou a první v řadě (plinta, ovál, kruh, žádný); server bez `pedestal`
  dělá plintu (dřív ovál). Miniatura stále vynutí kruh a po opuštění miniatury se vrátí plinta, dokud si zákazník
  podstavec nevybral rukou.
- **Strana jména:** výběr se otevírá na „Vpředu“ (`front`); „Vybereme sami“ (`auto`) zůstává poslední možností, protože
  ho mají starší figurky. Kdo si nechá `auto`: u dlouhého zvířete jméno vyjde na boku, u kompaktního vpředu
  (`pet_kind.stand`), proto výchozí není `auto`.
- **Jméno v okně ve vizoru** (`#figure-drop-name`) je totéž pole jako v panelu: příčina, že dřív přepnutí podstavce
  z okna nefungovalo, byla, že vložený skript stránky běží dřív, než okno v DOM je (`getElementById` vrátil `null`).
  Teď skript poslouchá na `document` (`input` pro jméno, `change` pro volbu s páníčkem). Přepnutí oval/plinta podle
  jména odpadlo (plinta je výchozí).
  **29. 11. 2026:** zrcadlení jména okno ↔ panel přešlo do `figure.ts` (blok s dialogem, vedle přání `figure-drop-wish`):
  obousměrně, okno vyvolá `input`/`change` panelového pole, na které skripty stránek reagují; stránka bez pole
  `pedestal_name` o štítek v okně přijde. Busta (`tools/figure.blade.php`) teď okno se jménem má také (`'name' =>
  figure.pedestal.name`, nad přáním); jméno u podstavce bez jména (`cut`, u figurky `round`) přepne na pojmenovaný
  (výchozí styl busty, u figurky plinta), ledaže podstavec vybral zákazník sám (`own`, jako u mazlíčka).
- **Plinta bez jména** je sourodý model: `stand` pro plintu bez textu nic nevyrývá (test: žádný `engraved_lines`,
  žádná chyba, jedno těleso).
- **Uložené volby:** podstavec se do uložených voleb stránky (a do adresy figurky) dostane jen, když ho zákazník vybral
  rukou (`form.dataset.pedestalOwn`, v úložišti `pedestal_own`); dřív uložený „ovál“ byl výchozí hodnota a nové
  výchozí nepřebíjí. Figurka otevřená adresou si nese podstavec, s nímž vznikla.

### 8.2 „Přegenerovat“ / „Změnit podstavec“ vedle „Přejít k tisku“ (15 Nov 2026)

- `figure.ts` si po `present()` zapamatuje, s čím model na scéně vznikl (všechna pole formuláře kromě souhlasu a
  fotky podle jména, velikosti a data), a při každé změně formuláře to porovná. Rozdíl jen v podstavci, jménu, druhé
  řádce nebo straně jména na stránce zvířete = **„Změnit podstavec“** (spustí `#figure-rebase`, zdarma). Cokoli jiného
  (styl, hrubost, s páníčkem, jiná fotka, druh, i velikost: ta se používá při generování, i při změně podstavce) =
  **„Přegenerovat“** (`form.requestSubmit()`, souhlas a limity hlásí panel jako dosud) a řádek říká, že nová generace
  se počítá do denního počtu zdarma.
- `ToolPage.secondary({label, why, run} | null)` v `tool_page.ts` je obecná druhá akce (`[data-again]` a
  `[data-again-why]` v kartě `#tool-go-card` a kopie v dolní liště telefonu); jiné nástroje ji mohou použít. „Přejít
  k tisku“ zůstává funkční. Tlačítko zmizí při generování, po změně podstavce a když se volby vrátí na původní.

## 9. Hranatý styl a výška podstavce (1 Dec 2026, branch feature/lowpoly-style)

The owner's picture: a gold faceted ("low-poly") bear on a black plinth with a name plate. Two additions to the pet (and to the
bust and the figure, see docs/AF.md §10): the faceted look, and a base whose height the customer sets. A third rule came with
them: a base must hold the weight of the figure.

**The faceted look (`style = lowpoly`).**
- Offered as the fourth style of the pet (`GenerationController::PET_STYLES`; with an owner beside the animal still the
  realistic look only). The slider "Hrubost" (`faces`, 300–3000, step 100, default 1200; fewer = more angular) belongs to it
  (`PedestalChanger::FACES_*`). The miniature keeps its own `roughness`.
- The generator is called as for the realistic look, with one difference: the texture is not asked for (`GenerationOptions::$texture = false`,
  Tripo `texture:false`; the 10 credits are saved), and `ModelFile::isLowpoly()` (`tool_params.lowpoly`) hides the coloured GLB and the
  "colour this model" link: the faceted model has nothing to colour.
- `mesh_tool.lowpoly()` runs after the cut (bust) and after the pet's `thicken`/`thinnest`, before `source_out` is written, so a
  base changed later starts from the faceted figure. Quadric edge collapse (`simplify_quadric_decimation`, repeated up to four
  times because a detailed figure does not reach a small goal in one pass: 296 000 faces ended at 5 000), `decimate_tool.cleanup`
  and `mend`; accepted when watertight, not more bodies than before and the volume within 3 %. The goal is tried, then twice the
  goal; otherwise the figure stays smooth and `lowpoly_error` is in the note (the page says it in grey). A figure that has
  fewer faces than the goal ×1.15 is taken as it is (that is also how a stored faceted figure is read again).
- The base and the name stay smooth. Note keys: `lowpoly_faces` (triangles of the figure), `lowpoly_volume_pct`,
  `lowpoly_coarse_limit` (the doubled goal was needed), `lowpoly_error`.
- Colours: `ModelPainter::auto` takes `engines.paint.auto_palette_lowpoly` (figure gold `#d4a531`, base black `#1b1b1d`, name gold)
  when the report has `lowpoly_faces`.
- Viewer: `Shown.flat` → `Viewer.setGeometry(..., flat)`: no welded vertices, no smooth normals, a normal per triangle, a gold
  flat-shaded material. Sent from `figure.ts` when the file's state says `lowpoly`.
- Not changed: price (`StatuePrice` tiers) and printing.

**The height of the base (`pedestal_h`, mm; nothing = automatic).**
- Request field `pedestal_h` of `POST /api/generate` and of `POST /api/files/{uuid}/pedestal`; stored in the request's `description`
  and the new file's `tool_params`; to Python as `extras["ped_h"]`. `PedestalChanger::heightRange(pet, type, target, measuredAuto)`
  gives `[min, max, auto]` (oval/round 2–40, plaque 8–40, column the same, a bust's socle/antique/classic 60–160 % of its own height);
  `none` and `cut` have no height. The page mirrors it in `look_controls.ts`; after a model exists the automatic value is the
  measured one (`pedestal_auto_mm`).
- The model's height is the figure's: the base comes on top. When `ped_h` differs from the automatic height, `mesh_tool` scales the
  figure as if the base had its automatic height (`ped_delta`), so the bounding box grows by the difference. Notes: `pedestal_h_mm`
  and `pedestal_auto_mm` (in the millimetres of the file), `pedestal_height` and `pedestal_auto` (before the final scaling).
- Plaque lettering: the dedication keeps a cap height of 3 mm (`pet_kind.MIN_CAP`), the name takes what is left of the waist; every
  line is fitted to 86 % of the face. Notes `text_cap_mm`, `text_width_mm`, `face_width_mm`.
- socle, antique, classic: the widths follow the figure, only the foot's height is the customer's (`sizes["foot"]` / `sizes["height"]`).

**Stability (`base_grown_for_stability`).** The centre of mass of the closed figure (`center_mass`) is projected on the bed. The footprint of
the base covers it with 15 % of the figure's height on every side (12 mm at least) and its shorter side is at least 35 % of the figure's height
(×1.06, the figure is scaled down a little with its base). A leaning figure gets the footprint stretched towards its weight. Pet: `pet_kind.stand`
(oval follows the stretched box, round is the disc round it, plaque is the box); bust/figure: the half width of round/square/hexagon/column/plaque
is at least 0.195 × the height and reaches the centre of mass plus the margin, the centre moves halfway towards the weight; socle/antique/classic_stem get
`r_foot` of at least 0.175 × the height (the profile keeps its proportions). Notes: `base_grown_for_stability`, `footprint_mm`,
`stability_shift_mm`. The page says "Podstavec je větší kvůli stabilitě." at the height slider. A low wide animal (a lying dog) keeps today's base.
The model's height is never grown by this rule.

**Tests.** `tests/Feature/LowpolyAndBaseHeightTest.php` (real Python on meshes made in the test: `MeshFixtures::pawedCylinderStl`).
**Open.** The classic block/disc and the bust bases take no stretch towards the weight (the chest decides their width); a bust seldom needs it.

**Slivers of the union (2 Dec 2026, PetWithOwnerTest).** The union of the figure and its base leaves triangles of no area (three
points nearly on a line) at the rounded edge of a plinth. In memory they hang on the body, but once the model is scaled and
written as STL (float32) their corners come apart: the file counts two shells more and is not watertight. `pet_kind._without_dust`
collapses the shortest edge of every such triangle (two corners into one) and drops the faces that vanish, only while the body
stays closed; the bust's union with its base in `mesh_tool` (`as_manifold(m) + as_manifold(ped)`) goes through the same.
