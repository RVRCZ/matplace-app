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
  Od 12. 12. 2026 má kontrola vlastní model (`ANTHROPIC_MODERATE_MODEL`, výchozí `claude-haiku-5-5`, prázdné = `vision_model`):
  starší model soudil tutéž fotku pokaždé jinak (stojící medvěd: `no_animal`, `pose`, v pořádku). Novější model před odpovědí
  přemýšlí, proto dostává `max_tokens` 1024 a `output_config.effort` `low` a odpověď se čte z bloku typu `text`. Když
  neodpoví, zeptá se kontrola jednou staršího modelu, teprve pak fotku pustí. Pravidlo pózy nově říká, že zvíře vzpřímené na
  zadních (medvěd, panáčkující pes, surikata) stojí a důvod `pose` platí jen pro hřbet na zemi. Zkoušeno na Romanově medvědovi,
  surikatě a třech zvířatech na zádech, každá fotka třikrát: 18 z 18 správně (starší model se starým pravidlem 9 z 18).
  Štěně na zádech s rukou na břiše naživo procházelo, dokud pravidlo nedostalo větu o ruce, která drbe břicho.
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
The model's height is never grown by this rule. The oval base of a bust or a figure (9 Dec 2026, docs/AF.md §11) keeps it with its
shorter half axis (never under the plinths' `stab_side / 2`).

**Tests.** `tests/Feature/LowpolyAndBaseHeightTest.php` (real Python on meshes made in the test: `MeshFixtures::pawedCylinderStl`).
**Open.** The classic block/disc and the bust bases take no stretch towards the weight (the chest decides their width); a bust seldom needs it.

**Slivers of the union (2 Dec 2026, PetWithOwnerTest).** The union of the figure and its base leaves triangles of no area (three
points nearly on a line) at the rounded edge of a plinth. In memory they hang on the body, but once the model is scaled and
written as STL (float32) their corners come apart: the file counts two shells more and is not watertight. `pet_kind._without_dust`
collapses the shortest edge of every such triangle (two corners into one) and drops the faces that vanish, only while the body
stays closed; the bust's union with its base in `mesh_tool` (`as_manifold(m) + as_manifold(ped)`) goes through the same.

## 10. The photo before and after the generator (4 Dec 2026, branch feature/photo-prep)

**The case.** Guest order 643 (4 Dec 2026): a phone photo of a woman in an armchair with a dog at her feet, a wall of photographs, a TV
and cables behind them. The generator made the sides and the back of the statuette out of the room (a second dog's head, straps, boxes),
the order page showed the model from behind / from the side, and it was offered for 39.60 EUR with nobody having looked at it.

**What was there already (and why it did not help).** `ai.clean_photo` (docs/AX.md) redraws the photo with Tripo's own image model
before the model is made, but when that picture is refused or fails the raw photo goes on (`description.clean_failed`): this is the most
likely road of order 643 (not checked on production data). Pets and figures were never turned (only busts are, `front=auto`), and Tripo's
models look to +X, so the viewer, which shows −Y, opened on a side. Nothing looked at the finished model.

**The four steps** (`App\Domain\Generation\PhotoPrep`, kinds `pet` and `figure`; the bust keeps its own cleaning and front):

1. **The clean picture** (`clean()`, ai_calls kind `photo_clean`). Before the generator, `gemini-2.5-flash-image` (the picture model of
   the trophy scripts; `App\Engines\Ai\GeminiImage::redraw`) draws the subject(s) alone and whole on white, same pose and look
   (`PhotoPrep::instruction`). A person sitting on furniture keeps a plain grey block instead of the armchair (a statuette cannot sit on
   air). The picture model tends to keep the framing of the photo, so a picture whose subject still runs out of an edge
   (`cutSides()`: more than a seventh of an edge is not white) gets 60 % empty room added there and is drawn once more
   (`prep.cut = completed | still`). The clean picture replaces the photo (`image_path`) and is deleted with it. When it cannot be
   drawn (error, timeout `AI_PHOTO_PREP_TIMEOUT`, 75 s): `prep.clean = failed`, `prep.clean_error`, and the job goes on exactly as
   before (Tripo's cleaning, then the raw photo). Runs under the same conditions as the old cleaning: one photo, or a wish; not for the
   cartoon style (that redraw makes its own picture); never when `AI_CLEAN_PHOTO=never`.
   **Colours** come from the clean picture, not from the original photo: the generator textures what it is given, and the photo has no
   colours for the completed parts (feet, tail) and wrong ones where furniture was removed.
2. **Who is to be on the statuette** (`subjects()`, `question()`, kind `photo_count`). The page sends `subjects=ask` with the photo
   (a hidden field; pages that do not send it are never asked). After the photo check, one cheap vision call counts people and animals.
   Pet page: an animal and anybody else → HTTP 409 `{error: ask_subjects, question: {options: [pet, all], default: pet, people, animals}}`,
   nothing is stored; the page shows the dialog `tools/_figure_subjects.blade.php` ("Jen mazlíček" preselected / "Všichni na fotce") and
   sends the photo again with the answer. Figure page: more than one → [main, all]. One subject, or the count failed: no question.
   `subjects=all` is kept in `description.subjects` and decides the instruction of the clean picture; on the pet page with a person it
   also sets `with_person` (§8: the plinth, the person's consent text `pet.consent.owner`, asked for in the dialog). With an answer the
   photo check does not refuse "several" / "a person" (`VisionDescriber` wants `pet_any`, `figure_any`).
3. **The front** (`judge()` → `engines/python/front_tool.py front`). The finished mesh is drawn from 24 sides (every 15°) and each
   outline is compared with the outline of the clean picture (IoU; plus the brightness pattern when the mesh has colours and the file is
   under `MP_FRONT_COLOUR_MAX_MB`, 40). The best side becomes the front: `mesh_tool normalize` takes `turn_deg`, and the viewer's
   `preview_turns` (now a fraction of quarter turns, `color_model.ts previewFit`) turns the coloured preview the same way. Tripo's own
   direction (+X) gets a small bonus, so a round subject is not turned at random; when the picture's background is not plain the
   bonus alone decides (`matched = false`). Written to `prep.front {turn_deg, azimuth, matched, score, colour, flipped}`.
4. **The check** (`judge()` → `compare()`, kind `photo_check`). One vision call gets the clean picture and one sheet of eight views
   (`front_tool.SHEET_VIEWS`: front, side, back, side nearly level; from above, back from above and both sides from above) and first
   counts, for each animal of the model on its own, its heads, tails, ears and legs (`prep.counts`, the most any one animal has); more
   than `PhotoPrep::MOST_PARTS` (1 head, 1 tail, 2 ears, 4 legs) is `extra_parts` whatever the rest of the answer says. Then it answers
   `extra_parts`, `foreign_objects`, `missing_subject`, `incomplete`, and the soft faults `loose_parts` (a stick or spike out of the
   mouth, a paw or the body, a loose piece beside it) and `hanging_limb` (a leg in the air where the picture shows it resting), + which
   view is the picture's side, + a note. Why (16 Dec 2026): the whippet Gumička came out twice with two tails, a stick in the mouth and a
   hind leg in the air, and the four level views with "when you are not sure, it is no fault" passed both; the second tail lay flat
   behind the body. Tried on the 15 pets of 13–16 Dec: both whippets caught, the other 13 passed.
   A fault → the mesh is thrown away and the model is made once more of the same picture (`prep.retries = 1`,
   `prep.first_fault`); a soft fault again → the model is offered all the same and `prep.check` keeps the fault for the owner; any
   other fault again → `PhotoPrep::reject`: status `failed`, error `photo_unfit`, no model, no order. The page says
   `pet.unfit` / `figure.unfit` ("… Zkuste prosím jinou fotku … Tento pokus se do denního limitu nepočítá." – failed requests are not
   counted by `GenerationRequest::usedToday`). The admin's activity stream shows a `photo_rejected` event with `step = check` and the
   fault (`ActivityStream::REASONS`). Never more than one retry (`min(1, ai.photo_prep.retries)`). When the vision is down the model goes
   on (`prep.check = unavailable`): an outage of a helper must not stop every order.

**Switches** (`config/ai.php`, `ai.photo_prep`): `AI_PHOTO_PREP` (default true; false = exactly what was made before, and the page asks
nothing), `AI_PHOTO_PREP_CLEANER` gemini | tripo (tripo: step 1 stays with Tripo's image model, the photo goes to nobody new),
`AI_PHOTO_PREP_VISION` gemini | anthropic (who counts and compares), `AI_PHOTO_PREP_TIMEOUT`, `GEMINI_IMAGE_MODEL`, `GEMINI_VISION_MODEL`.
`phpunit.xml` sets `AI_PHOTO_PREP=false`: the old suite runs as before and calls nobody; `tests/Feature/PhotoPrepTest.php` switches it on.

**Privacy (open, for Roman).** With the defaults the photo goes to Google (Gemini) as well. `pet.privacy`, `pet.privacy.owner` and the
processors list of the privacy page name Tripo, Meshy and Anthropic only. The texts were NOT changed; until they are, deploy with
`AI_PHOTO_PREP_CLEANER=tripo` and `AI_PHOTO_PREP_VISION=anthropic` (no new processor), or change the texts first.

**Trials (4 Dec 2026, real Tripo and Gemini, photos from Wikimedia Commons; `scripts/photo_prep_trial.php`, sheets by
`scripts/photo_prep_sheet.py` in `C:\tmp\photo_prep\`).** 220 Tripo credits.

| photo | route | result |
|---|---|---|
| woman on a chair with a dog, room behind | old (raw photo) | armchair and blanket in the model, opens on a side; 153 s, 40 cr |
| the same | new, "Všichni na fotce", texture | woman on a plain block, dog, no room; front = the photo's side; check ok; 226 s, 50 cr |
| beagle in a room | new | dog alone, tail completed; front ok (score 0.84); check ok; 161 s, 40 cr |
| two dogs cut at the chest | new, all | the picture came back clean but still cut; the model = a dog and a torso; the check of that day passed it. Led to the completion step (verified on that picture: both dogs whole) and to the fault `incomplete` (verified on that model: caught) |
| man cut at the knees (figure page) | new, texture | legs and shoes completed, whole figure, front ok (0.86), check ok; 189 s, 50 cr |

**Time and cost per generation.** Count at upload 3–9 s, 0.01–0.02 Kč. Clean picture 9–15 s, 0.9 Kč (twice when it was cut). Front
5–7 s (local Python). Check 7–11 s, 0.02 Kč. Together about +25–35 s and about 1 Kč on a generation of 140–230 s and 9–12 Kč. A retry
costs one more model (40–50 credits, 2–4 min); a refusal costs two models and earns nothing.

**Limits seen.** "Jen mazlíček" for a dog photographed from behind: the picture model turned it and invented the face. A completed
part is a guess (the sitting big dog of the cut photo came back standing). The retry is made of the same clean picture, so a fault that
comes from the picture repeats and ends in the refusal. The check was never seen on a model with an invented second head (none came
out of the trials); its positive cases are the cut puppy (real) and the faked answers of the tests.

**Not verified.** The Anthropic side (`pet_any` / `figure_any` wording, the `anthropic` vision driver) against the real API (no key
locally); the colour part of the front match inside the app (no gltfpack locally, so no light copy; verified by hand with the limit
raised); the dialog against the real server (walked in headless Chromium on a static copy of the pages with `/api/generate` faked:
the question, both answers, the person's consent); a real retry and a real refusal end to end; anything on production.

### 10.1 The view of a pet's photo (13 Dec 2026, Roman: "all are deformed, people's photos are bad")

The clean picture kept "the same side and the same angle as the photo", so a phone photo taken by a person standing over the dog
(request 564: big head, short legs) or straight from the front (566: the body and hind legs invented) reached the generator with
that view. Now `PhotoPrep::clean` asks the vision once more for a pet alone (`view()`, kind `photo_view`, answers
`PhotoPrep::VIEWS`: level, above, front, behind). `level` changes nothing. The other three change the words
(`instruction(..., $view)` → `levelled()`): the fault of the photo is named, "Do not repeat that view", and the animal is drawn
anew in the same pose from a camera at the height of its chest, three quarters to the camera, every leg down to the paw. The fault
has to be named: a soft "if the photo was taken from above, correct it" left the picture as it was. What was seen is kept in
`prep.view`. Not asked for a figure, for several subjects, for the words of GenerateModel (bust, cartoon, pet with owner). The vision
down = as before. Switch: `AI_PHOTO_PREP_VIEW=false`. Tried on the pictures of 564 and 566: the same dogs, level and whole, and
two Tripo models of them with true bodies (`matplace:generator-trial --kind=figure`). Not verified: sitting and lying animals, cats,
and how often the vision calls a good photo bad. The risk is what the photo does not show (a tail, the coat's length): it is drawn
"plain and natural for this animal".

### 10.2 A boy or a girl (14 Dec 2026, Roman: "Meggy je fenka a vyšel pes")

The generator (Tripo, image to model) gives a standing dog male parts whatever the picture shows: Meggy (requests 579, 580),
Kobe (572, 573) and the standing dogs before them; a sitting dog hides them. Tripo takes no words with a picture. Tried the same
evening (`matplace:generator-trial`, 4 × 40 cents): the pictures redrawn with `PhotoPrep::FEMALE` (a female, the belly smooth)
gave Meggy twice without them, Kobe (his photo shows a male) twice with them. A four-view sheet of a female drawn by Gemini was
no help either: it drew the male parts itself on the side view of Kobe, and drew no sides of Meggy.

So the pet page asks above the name "Je to kluk, nebo holka?" (`sex` = male | female, not required; `PhotoPrep::SEXES`,
texts `pet.sex*`, Maty knows it). A girl gets:

- `PhotoPrep::FEMALE` in every picture the model is made of (`instruction(..., $sex)` and the words of GenerateModel: cartoon,
  every side, the generator's own cleaning); not for several subjects (`subjects = all`) nor with the owner;
- `pet_kind.smooth_belly` on the finished model (extras `"sex": "female"`, before the miniature is grown and the source is kept):
  a level rising from the paws; below it the legs touch the ground and anything else hangs; a piece still small when the level
  reaches where it joins the body, low under it, inside the outline of the paws and in the hind two thirds (the brisket stays) is
  cut away (voxel block, manifold difference). A short tail hangs from high up and stays; a figure that does not stand on three or
  four legs (sits, lies, a person beside it) is left as it is. What happened is kept in the request (`belly`: cut | smooth |
  not_standing | skipped | failed, `belly_cut_share`). About 15 s.

Tried on the four trial models: the hanging part under Kobe's belly is gone, what sat between his thighs is a small rest; the
tails, the thighs and the chests are whole; the cut is a small flat face under the belly. Not verified: a print, cats, long-haired
dogs, a girl whose belly the generator leaves alone (it should say `smooth`). Tests: `PetSexTest`.

**26 Dec 2026 (requests 730 and 732, "to je vysmech").** Two faults on one statue of a sitting girl:

- *Male parts stayed, `belly = smooth`.* The rising level only found a piece that hangs free; a part lying along the belly
  never is. `pet_kind.smooth_belly` now opens the body with a ball of a twentieth of its length and takes off what the ball
  cannot reach, when it touches no ground, lies low, is short and lies inside the outline of the paws. All six statues of
  that day come out smooth, seen from below too. The same part is laid flat on `raw.glb` and `raw.light.glb` (extras
  `glbs`): until then the page went on showing it in the colours of the photo even where the print had lost it.
- *The dog sat, the statue stood.* The clean picture of a photo taken from above is drawn from a new side and lost the
  posture; the model was then compared with that picture, not with the photo. The look at the view now also names the
  posture (`prep.pose`), the words for the picture say it, and the picture that comes back is looked at: another posture is
  drawn once more (`prep.pose_kept`: yes, redrawn, lost). A customer's wish switches the look off (it may ask for another posture).

**A girl that sits (26 Dec 2026, request 734, branch fix/pet-girl-sitting).** `_sitting_parts`: the rump is one wide body on
the ground, the head is ahead of it, the chest is up (`belly_pose = sitting`). Taken: pieces on the middle line, low, ahead of
the rump's centre and behind the front paws. A piece on the ground goes only when a tail is seen behind the body; without one it
may be the end of a tail drawn forward under her (634, 635, 663, 685: those stay whole). The rule was set on 13 sitting statues
and looked at on ten of them, before and after; 32 others (standing, lying, two animals, a bear) keep the old rule.

The voxel grid was drawn at random, so the same statue could come out differently: 611, a standing dog, kept its male part in one
run of four. The grid now has a fixed seed and the parts are looked for on three grids; one find is enough. About 10-20 s.

Not covered: a girl that lies; a part that melts into the fur or into the edge of a flat-bottomed rump. Not verified: a print.

### 10.3 Another pose, a poor match, and the bust looked at too (19 Dec 2026, Roman: "generujeme mnoho šrotu", branch feature/model-quality)

Two models of 18 Dec were offered although they were scrap. Request 620, the sitting dog Aki: the model stood, was a
heavier dog and showed its back over the name; the check counted its parts, noted "standing instead of sitting" and
said ok. Request 621, a bust: two faces, the sculpted one at the back, the photo's face smeared over the back of the
head, and that side shown as the front; a bust was never looked at. Of the 31 finished pictures of the 46 statuettes
before them, the other pets and figures looked right from the page's own view.

- **`other_pose`** (asked, a soft fault): a subject stands where the reference sits or lies, and so on. A turned head or
  a paw held differently is no other posture.
- **`weak_match`** (measured, a soft fault, `PhotoPrep::weakMatch`): the score of front_tool for a coloured model is
  under `ai.photo_prep.min_match` (0.6; `AI_PHOTO_PREP_MIN_MATCH`, 0 = off), or the best side of a Tripo model lies in
  the back half. Aki had 0.5 at azimuth 195; the 22 checked statuettes before had 0.67 to 1.12 near azimuth 0. Counts
  also when nobody answered the comparison.
- Both are soft: one more model, and the second is offered whatever it has (the customer sees it; the fault stays in
  `prep.check`). Tried on Aki, 19 Dec: the second model of the same clean picture sat, tongue out, match 0.94.
- **The bust** (`PhotoPrep::judgeBust`, `ai.photo_prep.bust_check`, `AI_PHOTO_PREP_BUST`): eight views drawn from the
  generator's own front (`front_tool.py sheet`, turn 270 for Tripo; no matching, a head has one outline from the front
  and from behind), then one question: `faces`, `face_view` (the view of the first row with the sculpted face),
  `extra_parts`, `bad_face`, `missing_subject`. More than one face, no face, or a face not in view 1 of a Tripo bust is
  a fault; all are gross: one more model, then `photo_unfit`. Kept in `prep.faces`, `prep.face_view`, `prep.check`.
  Tried on the real models: 621 answered faces 2, face_view 3 twice; the good bust 606 faces 1, face_view 1 twice.
- Not done: turning a bust whose only face is at the back (it is made once more instead), and nothing tells the
  customer who left a contact that a model was refused.

### 10.4 "Send me the result" under the viewer, by e-mail or text message (19 Dec 2026)

The box of docs/AN.md §12.5 was in the panel, where nobody watching the viewer saw it. `figure.ts` moves it right after
`#tool-viewer-card` (a block of the stage on a computer, the next block on a phone: it covers nothing). It takes an
e-mail or, when `services.sms` has a login (`SMS_LOGIN`, `SMS_PASSWORD`; `App\Support\Sms`, sms-sluzba.cz API LITE),
a Czech or international mobile number: `generation_requests.notify_phone`, wiped with the address once the one
message went out (`GenerationReady::sendFor`, text `figure.sms.ready`). Without the login the page offers the e-mail only.

### 10.5 A failed model says so, and the farm's one offer (19 Dec 2026)

Roman, 19 Dec 2026: the visitor who left a contact hears when the model could not be made, and the farm, after it
looked at the finished model, sends one concrete offer with the link to the order. `App\Mail\GenerationReady` now
carries three messages (`what`): `ready` (as before, but the contact STAYS), `failed` (sent by the model's `updated`
hook whenever `status` turns `failed`, wherever in the run; the link is the tool's page without the model; the contact
is wiped) and `offer` (`GenerationReady::offer`: the statue's prices by height from `StatuePrice::tiers()`, the admin's
optional note, the link to the tool's page with the model, where the size and colours are chosen and the order made;
a text message names the lowest price). `generation_requests.offered_at` says the offer went; the contact is wiped
with it. `/admin/farm/passes` lists the waiting contacts on top ("Čekají na nabídku") with "Poslat nabídku" and
"zahodit" (wipes, sends nothing). Without an offer `matplace:prune` wipes the contact `OFFER_DAYS` (14) days after
the request was made. The consent line under the field, the ready mail and the privacy page (sections 2 and 8) say so.
SMS is on in production since 19 Dec 2026 (`SMS_ENABLED`, the old site's login).

### 10.6 A pet whose paws the photo cuts off (27 Dec 2026, branch fix/pet-photo-paws)

A guest from Facebook sent his puppy, sitting whole in front of the camera with only the tips of its paws outside the frame. The check
answered `cropped` and he left. The same photo asked again: refused 3 times of 29, so the old wording ("most of its body is outside the
frame or hidden") left the model to guess. Now `pet_any` says what is enough: the head, the chest and at least one front leg.

| Photo | old wording | new wording |
|---|---|---|
| the puppy, paws cut off | 26 of 29 passed | 16 of 16 passed |
| the same photo cut to the head / to the head and chest / to 85 % of its height (hardly any leg) | 0 of 12 | 0 of 18 |
| another guest's dog, a head and a chest on a blanket | 1 of 4 passed | 0 of 6 |
| the other kept pet photos, once each | as they were | the same answers |

Two clean pictures of the puppy were drawn with the steps of production: both sit, both are whole with all paws and the tail. Both
have two folded ears, on the photo one stands up. No 3D model was made of them. Tried and
left out: a warning by the home page's assistant that the photo shows a head only. It took the puppy's white woolly legs for his chest (2 times
of 2, with a narrower wording 1 of 4), and a tool that is sure opens at once, so its sentence is not read anyway.

### 10.7 One ear up, one ear down (27 Dec 2026, branch fix/pet-ears)

The puppy of 10.6 has one ear up and one folded; its clean pictures had a pair of folded ones. The look at the photo (`photo_view`) now
tells each ear too (`up`, `folded`, `hanging`, by the side of the picture). Only when one stands and the other does not, the words of the
picture say so (`PhotoPrep::eared`), and the finished picture is looked at (`withEars`): mirrored ears are put right in the picture itself,
two ears alike mean one more picture drawn from the photo. Never more than one more picture; `prep.ears`, `prep.ears_kept` (`yes`, `redrawn`, `lost`).
Not done with a wish, with several subjects, and for a bust or a cartoon.

Tried on the real services: the look named the puppy's ears right 4 times of 4 and marked 4 of 53 other kept pet photos, all four rightly
(two of them are the same dog). First pictures right: 2 of 4 of the puppy, 1 of 1 of another dog. Mirrored ears put right: 1 of 1. Two ears
alike: 0 of 4 when the picture was edited, 2 of 3 when the photo was drawn again. No 3D model and no print was made of these pictures.

### 10.8 The generator refuses the picture (2 Jan 2027, branch fix/refused-picture)

31 Dec 2026: Tripo refused two pictures of one visitor ("violation of content policy") and the visitor was told to try again. The filter
also refuses ordinary photos (a dog, 27 Nov 2026), so the sentence blames nobody: an outside service did not take it, choose another photo.
`Refusals::generatorRefused` knows the sentence and the task state `tripo_banned`; the request keeps the raw error for the admin, the API says
`photo_refused`, the pages show `refusal.*.refused`, the pass log keeps `error = photo_refused` with the raw words in `service_error`.

## 11. A refusal that looks like one, and the texts of every pass (5 Dec 2026, branch feature/pass-log)

**The case.** The owner on his phone, 5 Dec 2026: a face photo on `/tools/trophy` and a photo on the figure page. `POST /api/generate`
answered 422 `{"error":"photo_rejected","reason":"cropped","view":"front"}` three times and a longer 422 twice. To him the page
"crashed". Two causes: (1) the trophy page said one sentence for every refused photo ("Tuto fotku nemůžeme použít. Zkuste jinou.") in a
small red line under the whole window, below the fold on a phone, and the figure page's line sat at the bottom of the photo dialog,
which scrolls inside the viewer; (2) nothing on the server kept the reason: the owner is an admin, the `photo_rejected` event is not
written for staff (`Track::staff`), and `Log::info` leaves nothing in production.

### 11.1 What the customer is told (`App\Domain\Generation\Refusals`, `resources/js/calc/refusal.ts`)

- Every answer of `POST /api/generate` that starts no model now carries `code`, `title` and `message` (and `advice` for a refused
  wish) beside the old fields (`error`, `reason`, `view`, `limit`…), in the words of the **page that asked**. The page is known from the
  request: `page=giant` (new optional field, the giant statue sends it), `tool=trophy` (+ `kind=pet` → `trophy_pet`), else the kind
  (`bust`, `figure`, `pet`, `pet` + `with_person=1` → `pet_owner`); a request with words or a description only is `home`.
  `/api/part/ask` and `/api/part/design` answer a refused photo the same way (page `part`).
- **Codes.** The photo check's own words `cropped`, `no_animal`, `no_person`, `several`, `several_people` (`Refusals::CHECK_WORDS`); a
  free sentence of the content rules is sorted by `Refusals::photoCode()` into `content` (nudity, violence, weapons, hate), `unclear`
  ("no clear single subject…") or `unknown`. Others: `wish`, `unfit`, `failed`, `limit`, `global_limit`, `credit`, `throttled`,
  `consent`, `too_big`, `not_image`, `prompt`, `wish_long`, `name_long`, `validation`, `unavailable`, `network`.
- **Texts.** `refusal.<page>.<code>`, else `refusal.any.<code>`, else the page's `unknown` (lang/src/pass_log.json → cs/en/es, 82 keys).
  `Refusals::ON_PAGE` lists what the check can answer on which page; each of those has the page's own sentence. Examples for
  `cropped`: figure page "…nebo nahoře přepněte na Bustu…", trophy page "…Vyberte fotku celé postavy, nebo zvolte hotovou figuru z
  nabídky nahoře, nebo figuru popište slovy.", giant statue "…nebo nahrajte vlastní 3D model." The old keys (`figure.rejected.*`,
  `pet.rejected.*`, `trophy.photo.rejected`, `giant.photo.rejected`, `part.rejected`) stay in the files but the pages no longer read them.
- **Validation** of `/api/generate` no longer answers in the framework's English ("The consent field must be accepted."): 422
  `{error: validation, field, errors, code, title, message}` with `code` = `consent` | `too_big` | `not_image` | `prompt` | `wish_long` |
  `name_long` | `validation`. `errors` is as before.
- **A reached limit** (429) carries the sentence too: how many free models, then "with an account :m a day" (a guest whose account
  would have more) or "tomorrow", then what the page still offers today (`refusal.<page>.limit.else`: trophy "Hotové figury z nabídky a
  vlastní model můžete použít i dnes.").
- **On the page** (`refusal.ts`): one box that stays (red frame, title, sentence; `role=alert`, `data-refusal=<code>`), put at the
  input that was used and brought into view once the window is back (the window of the ways is hidden while the dots are over the
  viewer). It goes away with the next try or another photo. Where: figure / pet page – first line of the photo dialog in the viewer and
  above the panel's line under the button; trophy – above "Vytvořit z fotky" / "Vytvořit figuru" inside the opened way; giant statue –
  above its photo button; part – above "Navrhnout díl". What only the browser knows (no connection, an answer that is no JSON, the
  framework's 429 of ten tries a minute) is read from `window.MP_REFUSALS`, printed by the page from `Refusals::forPage()`.
- **The input stays.** A refused front photo is no longer taken out of the form on the figure, pet, trophy and giant pages (it is framed
  red): the advice may be to use it another way (a bust of a face photo, "Jen mazlíček", "Osoba" instead of "Zvíře"). The wish, the
  name, the description and the choices were kept before and still are. The part page still takes the refused photo out (its other
  photos and the sentence stay).
- Not changed: the home page's search box (`search.ts`: it sends a description token or words, never a photo or a wish; its limit and
  failure texts sit beside its button). Its attempts are in the pass log (page `home`).

### 11.2 The texts of every pass (`App\Domain\Generation\PassLog`, table `generation_passes`)

One row for every attempt and every step after it, **the refused ones and the admin's own included**:

| step | written by | outcome |
|---|---|---|
| `request` | `GenerationController::store` (every exit: validation, wish, photo check, question, limit, exception, 201) | accepted / refused / asked (409) / failed |
| `refine` | `GenerationController::refine` | accepted / refused / failed |
| `part_ask`, `part_design` | `PartController` | accepted / refused / failed |
| `prep` | `GenerationRequest` `updated`, when `description.prep` changed (clean picture, front, check, retry) | step |
| `result` | `GenerationRequest` `created`/`updated`, when the status became done or failed | finished / failed |

Columns: `page`, `kind`, `step`, `outcome`, `anonymous_session_id`, `user_id`, `is_admin` (`Track::staff`: an admin, an admin's browser,
our test runs), `locale`, `http_status`, `error` (photo_rejected, wish_rejected, daily_limit, validation, an exception's class; for a
result our code or `engine_error`), `reason_code` (the code the sentence was chosen by; for prep/result the fault of the check),
`reason_text` (**the check's own words as they came**, the validation errors, the check's note), `wish`, `prompt` (description / refine
instruction / the part's sentence), `pedestal_name`, `pedestal_dedication` (as typed), `understood` (JSON: the wish reader's answer
`{ok, instruction, reason}`, `{unread: true}` when it was down; the part designer's questions), `message` (what the customer was
told), `options` (JSON: style, faces, pedestal, target_mm, subjects, tool, the verdict of the check per side `checks`, the question
`question`, for a result the engine, cost and what the description keeps), `prep` (JSON as in §10: `clean`, `cut`, `clean_error`,
`front {turn_deg, score, matched…}`, `check`, `check_note`, `retries`, `first_fault`, `judge_ms`), `timings` (JSON: `wish_ms`,
`check_ms`, `count_ms`), `service_error` (an outside service's own error text: the wish reader, the engine, the clean picture),
`generation_token`, `duration_ms` (the request; for a result the time since the generation was created).

- **Never stored:** the photo, the IP address, an e-mail. `PassLog::text()` cuts every text at 2 000 characters and blots out an e-mail,
  an IPv4 address and a `key=` / `token=` value of an address typed or returned inside a text.
- **Never breaks the request:** every write is wrapped; a failure is one warning (`Pass log: the row was not written`).
- **Production's log** (level warning): every refused or failed row is one line,
  `generation refused: photo_rejected/cropped on trophy (request, pass 123)`.
- **90 days:** `matplace:prune` (daily 03:30) deletes older rows (`GenerationPass::KEEP_DAYS`); the privacy page says so in section 7
  (`lang/*/privacy.php`, a new list item – the wording waits for the owner's approval).
- **Admin:** `/admin/farm/passes` ("Průchody nástroji", linked beside "Aktivita na webu" and "Proč odcházejí"): newest first, 100 a
  page, filters by page, outcome and who (everybody / customers only / the admin's own), a row opens to the full texts; links to all
  steps of one model and all attempts of one visitor.
- **Not in the log:** an attempt stopped by the route's own throttle (10 a minute) never reaches the controller; the steps of a bust's
  own cleaning are not `prep` (only `PhotoPrep` writes `description.prep`), its result row is there.

### 11.3 Tests and what was looked at

`tests/Feature/RefusalMessagesTest.php` (every page × every reason × cs/en/es has a sentence; a new word in `VisionDescriber`'s
prompts, a new page that posts to `/api/generate` or a script that does not use `refusal.ts` fails it; the answers of the endpoint per
page) and `tests/Feature/PassLogTest.php` (rows for refused photo, free reason, refused wish, accepted + result, prep step, engine
error, admin, validation, limit, 404, refine; nothing of the photo/IP/e-mail; the write may fail; cut and blotted texts; prune; the
admin page and its filters). The services are fakes (`Http::fake`, `FakeAssistant`, `FakeGenerator`).

Rendered: headless Chromium at 390×844 and 1440×900 against the local server, `/api/generate` (and `/api/part/ask`) stubbed with the
answers the server builds; for each case the box had to be whole inside the window and the photo and texts still in the form
(`C:\tmp\passlog\tools\walk.py`, screenshots in `C:\tmp\passlog\`).

**Not verified:** a real phone; Safari; the real photo check's wording (its sentences are sorted by keywords: a sentence sorted wrongly
gets the page's general text, and its raw words are in the row); anything on production.

### 11.4 The customer's own photo, kept 14 days (14 Dec 2026, Roman: "asi budeme muset na chvili ukladat i zdrojove fotky")

A refused "Rex" (the check saw a person, nobody could look at the photo) and the deformed statues of 13 Dec could not be
looked into: the photo was gone the moment the clean picture replaced it or the check refused it. Now
`App\Domain\Generation\KeptPhotos` copies the front photo of a pet, a bust or a figure as it comes (GenerationController,
before the check), for every outcome, to `storage/app/kept-photos/<Ymd>-<random>.<ext>` (outside `photos/`, so the tests that
see `photos/` emptied still hold). Its name is the pass option `kept_photo`; `/admin/farm/passes` shows it in the pass
(filter "jen s fotkou"), served by `admin.farm.passes.photo` only to the admin, only when the file is a picture, no-store.
`matplace:prune` deletes it after `AI_PHOTO_KEEP_DAYS` (14) days; 0 keeps nothing and deletes what was kept. The texts say it:
`pet.privacy`, `pet.privacy.owner`, `figure.privacy`, `maty.guide.consent`, the three consents (`figure.consent`,
`pet.consent`, `pet.consent.owner`, "… a 14 dní uchováme"), the refusals of the pet with its owner ("Fotku jsme nepoužili"),
the privacy policy (purpose with consent, art. 6(1)(a); the storage lines) and Maty's knowledge. A signed-in customer who
ticked the consent before (`users.photo_consent_at`) is not asked again. Tests: `KeptPhotosTest`.

