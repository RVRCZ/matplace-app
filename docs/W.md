# W: 3D mapa města nebo krajiny (session B)

Větev `feature/map-maker` (z `main` 68829b5, 10. 10. 2026), zadání `docs/prompts/mapa.md`, předloha printpal „3D Map
Maker“ (AI, 4–6 minut, po přihlášení). Nástroj `/tools/map` (kind `map`): z názvu místa mapa k tisku. Město = budovy
s výškami, silnice, voda, železnice a zeleň z OpenStreetMap na plochém podkladu; krajina = reliéf z výškových dlaždic
s vodou, silnicemi a obcemi na povrchu. Bez AI, z otevřených dat, do minuty, zdarma, bez účtu, s koncem na farmě
(tři barvy nad sebou) nebo ve stažení.

Nic se netisklo a na serveru jsem nebyl. Co je ověřené a čím, je v sekci 6.

## 1. Co vzniklo

### Data (`App\Domain\Tools\MapData`, jen PHP, jen síť)

- `places($q, $lang)`: Nominatim `search?format=jsonv2&limit=6&addressdetails=1&accept-language=`, `User-Agent:
  matplace.com tools (info@matplace.com)`, cache 30 dní (`Cache::remember`, klíč z jazyka a dotazu), 1 požadavek/s
  přes `RateLimiter::attempt('map:nominatim')` s čekáním (`slot()`). Souřadnice „50.0875, 14.4213“ (i s desetinnou
  čárkou) jsou místo samy o sobě, nic se neptá.
- `osm($lat, $lon, $sideM, $kind)`: jeden dotaz Overpass na čtverec, `out body; >; out skel qt;`. Město: budovy
  včetně relací, silnice, železnice, vodní toky a plochy, lesy/louky/parky/zastavěné plochy. Krajina jen to, co leží na
  reliéfu: řeky a kanály, vodní plochy, zastavěné plochy (`landuse=residential`) a silnice – do 6 km všechny mimo
  pěšin/cest/obslužných, nad 6 km jen hlavní (motorway…tertiary); 20 km Prahy by jinak stahovalo statisíce budov,
  které krajina zahodí (Krkonoše 20 km: 3,5 MB). Odpověď na disk `storage/app/maps/osm/<sha1 lat|lon|strana[|landscape]>.json`
  na 30 dní; 1 dotaz za 2 s z celé aplikace; servery po řadě `overpass-api.de`, `overpass.kumi.systems`,
  `overpass.openstreetmap.fr` – při selhání (HTTP chyba, nebo 200 s `remark` a prázdnými `elements` = přetížení)
  další; jinak `MapDataUnavailable('osm_down', 'server: odpověď; …')`, detail jde do logu a do `timings.failed_why`.
- `dem($lat, $lon, $sideM, $zoom)`: dlaždice Terrarium `s3.amazonaws.com/elevation-tiles-prod/terrarium/z/x/y.png` na
  disk `storage/app/maps/dem/z/x/y.png` (rok), nejvýš 36 dlaždic (`area_too_big`), zoom 12 pro krajinu.
- Python nikdy na síť nejde: dostane `{osm: cesta, dem: [{z, x, y, path}], center, side_m, zoom, font, params}`.

### Stroj (`engines/python/map_tool.py`, offline)

`build params.json out.stl` a `preview params.json out.png`; fáze do `<out.stl>.stage` (reading, buildings, roads,
terrain_mesh, writing, done).

- Projekce: Web Mercator relativně ke středu, zpět na metry v zeměpisné šířce středu (× cos φ₀), rovnou do mm
  podložky (`k = okno_mm / strana_m`). Okno = podložka bez rámu.
- **Město** (`city_layers`, `build_city`): budovy z `way` i multipolygonových relací (vnější kusy se skládají po
  koncových bodech, vnitřní jsou díry, even-odd); výška `height` („12“, „12 m“, stopy) nebo `building:levels`×3 m,
  jinak `default_h`, mezi 2 a 150 m; v tisku **nejméně 1 mm** (6 m domek na mapě 2 km je 0,45 mm, jedna vrstva).
  Budovy se seskupí podle výšky (0,1 mm), sjednotí ve 2D (`batch_boolean`), od nejvyšších k nejnižším se odečtou
  vyšší půdorysy (pásy se v půdorysu nepřekrývají, jen dotýkají), pak extruze a jedno sjednocení. Silnice = pás
  (čtyřúhelník na segment + kruh v každém bodě) o šířce podle druhu (dálnice 12 m … pěšina 2 m), nejméně 0,8 mm,
  sjednocené, bez půdorysů budov; vyvýšené 0,6 mm na podkladu nebo zapuštěné. Železnice 3 m zapuštěná 0,4 mm, voda
  (plochy i toky s šířkou řeka 20 m, kanál 10, potok 4) zapuštěná 0,8 mm, zeleň zapuštěná 0,4 mm (volitelná) –
  **nikdy pod silnicí, kolejí ani budovou** (most je plný, nic nevisí). Podklad = okno × `base_h`, rám = prstenec do
  `base_h + 1,2`, název na přední hraně rámu (`shape2d.text`, výška písma 0,6 šířky rámu, zmenšený, ať se vejde,
  vyvýšený 0,6 mm). Vše jedno těleso.
- **Miniatura**: rohy budov zaoblené (otevření + zavření s kulatým spojem, poloměr 0,6 mm·k, min. 0,4 mm), výšky
  ×1,5, silnice ×1,4, rám a podklad s kulatými rohy. **Hladká**: otevření s ostrými rohy odstraní půdorysy užší než
  0,8 mm.
- **Krajina** (`heightmap`, `relief_solid`, `build_landscape`): výšky bilineárně z mozaiky dlaždic (`map_coordinates`)
  na mřížku 160–320 buněk (2 buňky na mm okna), rozsah 0,5.–99,5. percentil, `Z = base_h + (h − min)·k·převýšení`;
  voda, silnice a obce se **vryjí do mřížky** (voda −0,8 mm, silnice +0,6, zastavěné plochy +3 mm, přes vodu most)
  místo booleovských operací na síti o 150 000 trojúhelnících (ty trvaly 11 s; teď 0,2 s). Těleso = povrch mřížky +
  čtyři stěny + dno, orientace ručně (povrch proti směru hodin shora, stěny po obvodu, dno vějířem), `trimesh`
  potvrzuje `is_watertight`. Rám a název stejně jako u města (jedno sjednocení s malým tělesem).
- **Barvy podle výšky**: město `color_changes = [{z: base_h, silnice}, {z: base_h + 0,6, budovy}]` (zapuštěné silnice:
  jen budovy), krajina `[{z: base_h, terén}]`; `regions` pro viewer stejné výšky (podklad do `base_h`, dál). Spodních
  0,6 mm budov je proto v barvě silnic – stejná daň jako u cedulky s vyvýšeným písmem.
- **Náhled** (`preview`): 600 × 600 shora, u města zeleň, voda, koleje, silnice, budovy, rám, měřítko (zaokrouhlená
  pětina strany); u krajiny stínovaný reliéf (světlo od severozápadu, sklony 2×) s vodou, silnicemi a obcemi.
  Hlavička `X-Map-Meta` {buildings, roads_m, relief_m, scale}.

### PHP

- `MapBuilder`: `FIELDS` (size 80–250/150, base_h 3–10/4, frame_mm 3–15/6, default_h 3–30/6 m, exaggeration 1–3/1,5),
  `CHOICES` (type, style, side, roads), `SIDES` (město 500/1000/2000, krajina 2000–20000; `clean` vrátí
  nenabízenou stranu na prostřední), `FLAGS` (frame, water, roads_on, rail, green, towns), `TEXTS` (name 40, place
  120), `PARTS` (město base/roads/buildings, krajina base/terrain), barvy dílů jako `{code: hex, hex}` (volná barva
  od session D; kód cívky nebo vestavěné jméno se převede na hex), `create()` → `ModelFile` (origin tool, origin_ref
  map, `tool_params`) + `BuildMap`, `sources()`/`sourcesOf()`, `build()`/`preview()` nad soubory, `report()` (fáze ze
  `.stage`), `demFixture()` (dlaždice kopce kreslené GD pro ukázky a testy), `fixture()`.
- `BuildMap` (fronta `interactive`, tries 1, timeout 600): fáze `osm` → `terrain` (PHP) → fáze Pythonu → `done`;
  do `tool_params` `notes` (měřítko, datum dat, počty), `regions`, `color_changes`, `multi_material = false`;
  `ProcessModelFile::dispatchSync`; selhání = `status failed`, `error` = kód (`osm_down`, `dem_down`, …).
- `MapApiController`: `POST /api/tools/map/places`, `/preview` (PNG), `/` (create; limit 3/den bez účtu, 20 s účtem,
  admin bez limitu, 429 s `retry_in` a textem „další půjde za :h h“). `MapToolController` stránka.
- Sdílená místa, kam jsem jen **přidal**: `routes/web.php` (4 cesty), `ToolGate` (jedna větev `api.tools.map.*` →
  `canOpen('map')`), `ModelFile::builtForPrinting` (`MapBuilder::KIND`, aby farma a 3MF četly `color_changes`),
  `UploadController::describe` (`'map' => MapBuilder::report`), `config/tools.php` (`map`, tři ukázky z fixtury),
  `ToolExamples` (ukázky a karta mapy z fixtury, barvy podle `regions`), `tool_page.ts` (modul `map`), `api.ts`
  (`FileInfo.map`), `lang/*/tools.php` (název, popis, slova). Farma, kalkulace, okno barev, `page.blade.php`,
  `param.ts`, `edit.ts` beze změny.

### Stránka (`tools/map.blade.php`, `resources/js/calc/map.ts`, `lang/*/map.php`)

Kroky **Místo · Nastavení · Barvy · Materiál a počet kusů** (poslední je společný). Místo: pole + Hledat (Enter),
seznam míst (název, druh, země, celá adresa), jedno místo rovnou; Město/Krajina; rozsah (nabízí se jen strany daného
typu); **2D náhled oblasti** po výběru místa a po každé změně (zpoždění 400 ms), pod ním počet budov, metry silnic a
měřítko. Nastavení: styl, velikost (s živým měřítkem „1 : 6 700“), výška podkladu, rám + šířka + název (název se
předvyplní z místa, dokud ho návštěvník nepřepíše), u města výška budov bez údaje a vyvýšené/zapuštěné silnice, u
krajiny převýšení, zaškrtávátka podle typu. Barvy: řádek na díl s oknem barev. Tlačítko **Vytvořit mapu** → fronta,
fáze se ukazují (`map.stage.*`), výsledek na scénu (`regions` → barvy podle výšky), rozměry, cena, stažení (projekt
3MF s výměnami, STL), „Pokračovat ke kalkulaci“; fakta pod cenou (budovy, silnice, datum dat / převýšení); varování
`no_buildings`, `no_roads`, `flat`. `?from=uuid` otevře návrh se stejným místem a nastavením a ukáže model.
Atribuce „Data © přispěvatelé OpenStreetMap (ODbL) · Výšky: Mapzen / AWS Open Data“ je pod cenou.

### Texty a SEO

`lang/{cs,en,es}/map.php` (vše na stránce, fáze, chyby, varování, atribuce), `lang/*/tools.php` (`map.title/hint/
action`, hledací slova), `lang/*/tools_seo/map.php` (titulek, popis, dva odstavce, čtyři kroky, šest otázek: data a
přesnost, velikost, tři barvy, snímek mapy ne, licence ODbL s prodejem, limit map). Karta a tři ukázky
(`matplace:tool-examples map --force` a `--card`) jdou **offline** z `tests/fixtures/maps/mesto.json` a z dlaždic
kreslených `demFixture()`.

## 2. Rozhodnutí a proč

1. **Všechno síťové v PHP, Python offline.** Testy jedou s `Http::fake()` nad fixturou, stroj jde zkoušet z příkazové
   řádky, a limity služeb hlídá jedno místo (`RateLimiter`).
2. **Barvy podle výšky, ne díly.** Mapa je jedno těleso; farma i 3MF už umí výměny ve výšce (`color_changes`), viewer
   maluje `regions`. Žádné díly po barvách (`OrderService::ASSEMBLED` mapu neobsahuje).
3. **Krajina má dvě barvy** (podklad, terén), ne tři: voda je zapuštěná do povrchu v různých výškách, výměnou ve
   výšce ji obarvit nejde; v náhledu modrá je. Zadání psalo `[{z: …}]` pro vodu – nešlo by to.
4. **Budova nejméně 1 mm, Miniatura zaobluje, Hladká odstraňuje úzké půdorysy, nic se nevyřezává pod silnicemi a
   budovami** – schváleno řídící session 10. 10.
5. **Krajina vrytá do mřížky.** Booleovské operace vody a silnic na síti reliéfu trvaly 11 s (a `trimesh.fix_normals`
   15 s); ruční orientace stěn a úprava `Z` přímo v mřížce dávají 0,2 s a stejný výsledek.
6. **Overpass 200 s `remark`** (přetížení) je selhání → záloha (řídící session).
7. **Limit 3/20 map za den** vlastním klíčem `map:<ip|user>` (`RateLimiter::hit` na 86 400 s), náhled oblasti se
   nepočítá; 429 nese `retry_in`.
8. **Snímek mapy jako vstup ne** (zadání): stránka a SEO to říkají.
9. Nominatim i Overpass dostávají `accept-language`/dotaz v jazyce stránky; názvy míst v seznamu jsou tedy česky na
   české stránce.

## 3. Rychlost (lokálně, Windows, 10. 10. 2026)

| vstup | stažení (Overpass + dlaždice) | stavba (bez startu interpretu) | trojúhelníků |
|---|---|---|---|
| fixtura město 500 m, 150 mm, rám s názvem | – | 0,3 s | 5 300 |
| fixtura krajina 5 km, 150 mm, mřížka 276, rám | – | 0,2 s | 154 000 |
| Praha, Staroměstské náměstí, město 500 m, 200 mm (373 budov) | 2,5 s | 0,5 s Sleek · 0,8 s Miniatura | – |
| totéž, město 1 km | – | 1,3 s Sleek · 1,9 s Miniatura | – |
| totéž, město 2 km (2 788 budov, 227 km silnic, odpověď 9,7 MB) | 6,6 s | 4,9 s Sleek · 5,8 s Miniatura · 250 mm 5,7 s | 291 000 · 384 000 |
| náhled města 2 km | – | 2,7 s | – |
| Krkonoše, krajina 20 km, 200 mm, 2× (odpověď 3,5 MB, 16 dlaždic, reliéf 1 087 m) | 14,7 s | 1,5 s · náhled 1,5 s | 208 000 |
| Sněžka, krajina 5 km, 200 mm, 2× (4 dlaždice, reliéf 747 m, výška 63 mm) | 14,8 s | 1,1 s · náhled 0,9 s | 207 000 |

Start interpretu a knihoven ~0,6 s navíc. Vše hluboko pod cílem 30 s na 1 km; o čas rozhoduje Overpass, ne stroj.
Overpass kolísá: 2 km Prahy jednou (11 s) skončilo 503 `osm_down` a napodruhé prošlo za 6,6 s. Hlavní server dává
2 sloty na adresu (429, když jsou vyčerpané; `/api/status` říká kdy se uvolní), `overpass.kumi.systems` vracel
10. 10. večer 500 na cokoli, proto je třetí server `overpass.openstreetmap.fr` (odpověď 0,4 s). Chybová zpráva v logu
(`BuildMap failed`) jmenuje odpověď každého serveru.

## 4. Testy (`tests/Feature/MapToolTest.php`, bez sítě: `Http::preventStrayRequests()`)

Stránka ve třech jazycích (kroky, atribuce, háčky skriptu, `?from`); místa z Nominatimu jednou a pak z cache
(1 HTTP), souřadnice bez sítě, geokodér mimo provoz = 503 s textem; město z fixtury přes frontu (sync): `ready`,
rozměry, `notes` (5 budov, metry silnic, měřítko, datum), `color_changes` dvě výměny, `colorChanges()`,
`designColors()` tři barvy, `regions`, `tool.url`, projekt 3MF s `M600` nad podkladem, druhá mapa téhož čtverce bez
dalšího požadavku; Miniatura 1,5× vyšší, zapuštěné silnice jedna výměna; krajina z dlaždic kreslených v testu:
`relief_m` ≈ 400, výška ≈ `base_h + 400·2·k`, bez `not_watertight`, dvě barvy; náhled PNG 600 × 600 s barvou budovy
na místě budovy; Overpass mimo provoz = `failed` s `osm_down` (záloha zkoušena), texty fází a chyb ve třech jazycích,
limit tři mapy, nenabízená strana vrácena, špatné souřadnice 422; ukázky offline (`Http::assertNothingSent()`),
`ToolSeo::tools()` zná mapu.

## 5. Nasazení (řídící session)

- Žádná migrace, žádný nový balíček PHP, npm ani Pythonu (scipy, scikit-image, trimesh, manifold3d, Pillow,
  fontTools jsou na serveru). `npm run build`.
- Složky `storage/app/maps/osm`, `storage/app/maps/dem`, `storage/app/tmp/map` si PHP založí samo; musí být
  zapisovatelné pro www-data (jako `storage/app` jinde).
- Server musí ven na `nominatim.openstreetmap.org`, `overpass-api.de`, `overpass.kumi.systems`,
  `overpass.openstreetmap.fr`, `s3.amazonaws.com` (ověřeno 10. 10. řídící session: Nominatim a Terrarium 200;
  Overpass `/api/interpreter` POST ze serveru nezkoušen – z vývojového PC ano, sekce 3).
- Po nasazení nástroj **skrýt** v `/admin/tools` (zadání); Roman ho zapne po zkoušce. Zkouška: `/tools/map`, hledat
  „Staroměstské náměstí“, náhled, Vytvořit mapu (město 500 m), výsledek, kalkulace, `/farm?file=` s dvěma výměnami.
- Fronta: `BuildMap` běží na frontě `interactive` jako úpravy modelů; worker ji musí poslouchat (už poslouchá).

## 6. Co není ověřené

- **Skutečná data jen z jednoho kraje.** Lokálně prošla Praha (500 m, 1 km, 2 km; relace budov, `building:part`,
  `height`) a Krkonoše (20 km, 5 km), čísla v sekci 3, náhledy vypadaly správně (řeky, zástavba, silnice, stín reliéfu).
  Jiná města mohou mít kraje, které Praha nemá (budovy bez `height` jsou na `default_h`; relace s více vnějšími
  kusy se kreslí po kusech).
- **Nic se netisklo.** Silnice 0,6 mm na podkladu, budovy od 1 mm, zoubky zapuštěné 0,4 mm: z náhledu. V krajině 20 km
  je zástavba (`landuse=residential`) hodně drobných skvrn zvednutých 3 mm – po prvním tisku posoudit, zda je nespojit
  (offset) nebo nechat jen v barvě.
- **Stránka proklikána jen v headless Chromu** proti živým službám (10. 10.): hledat „Staroměstské náměstí“, náhled,
  Vytvořit mapu (město 500 m, 373 budov), stav `ready`, odkaz na Pokračovat. V běžném prohlížeči ještě ne.
- **Limit `fastcgi` hlaviček**: `X-Map-Meta` je krátká (< 200 B); `X-Model-Meta` tu není (model jde přes soubor).
- **Druhé kolo** (zadání 3.8.5): značky míst, popisky ulic v náhledu, export jen reliéfu – ne teď. Co z druhého
  kola Roman zadal po první zkoušce (přestavba po změně, střechy, věže, pořadí serverů), je v sekci 7.

## 7. Kolo 2 (10. 10. 2026 večer): přestavba po změně, střechy a věže, pořadí serverů

**Přestavba po změně.** Chyba stránky: po prvním výsledku zůstal hlavnímu tlačítku odkaz na kalkulaci (`Stage.go`
slučuje `href` a `run`, odkaz má při kliknutí přednost), takže změna místa ani parametru nevedla k nové mapě. Teď
změna kteréhokoli parametru i volba jiného místa vrátí tlačítko do „Vytvořit mapu“ (`href: null`, `run: create`);
starý model zůstane na scéně, dokud není nový; 2D náhled se obnovuje jako dřív. Proklikáno v headless Chromu proti
živým službám: Staroměstské náměstí → mapa (1 142 budov, 616 se střechou, 73 věží) → volba Ploché → Tábor → tlačítko
„Vytvořit mapu“ → druhá mapa (1 045 budov, 3 věže), stránka zůstala, bez chyb v konzoli.

**Střechy a věže (`map_tool.py`).**
- Data navíc z Overpassu (město): `way["building:part"]`, `way["man_made"="tower"]`, `node["man_made"="tower"]`.
  Klíč cache města končí `|parts`, takže odpovědi z prvního kola (bez částí) se stáhnou znovu.
- Druhy: **věž** = `man_made=tower`, nebo `building:part` s `tower:type`, `building:part=tower|steeple|bell_tower`,
  nebo s jehlanovitým `roof:shape` (pyramidal, dome, onion, cone); **dům** = `building` ∈ house, residential, detached,
  semidetached_house, farm, terrace, bungalow; jinak **budova**; **část** (`building:part`).
- Výška: `height`, jinak `building:levels`×3, jinak výchozí z panelu; věž bez údaje 2,5× výška budovy, v níž stojí
  (střed věže v jejím půdorysu), jinak 2,5× výchozí. Věž mapovaná jako bod = čtverec 5 m.
- Střecha podle `roof:shape`: sedlová (gabled, gambrel, round, skillion, saltbox), valbová (hipped, half-hipped,
  mansard), stanová (pyramidal, dome, onion, cone). Bez tagu: sedlová u domů ve volbě **Šikmé u domů** (výchozí),
  žádná ve **Jen podle dat**, žádná nikde v **Ploché**; věž bez tagu dostane jehlan jen v Miniatuře. Výška střechy
  `roof:height`, jinak `roof:levels`×3, jinak 35 % výšky stěn (špička věže 50 % stěn); celková výška zůstává `height`.
- Geometrie: stěny jdou do pásem podle výšky jako dřív (sjednocení, zaoblení/odstranění úzkých), střecha je zvlášť
  nad každou budovou: nejmenší obalový obdélník půdorysu (rotující kalibry nad konvexním obalem), půdorys posunutý do
  jeho středu a otočený hřebenem podél delší strany, `CrossSection.extrude(h, scale_top=…)`: sedlová (1, 0) – vrch je
  úsečka přes celý půdorys; valbová ((L−W)/L, 0) – hřeben kratší o kratší stranu, valby mají sklon jako okapy; stanová
  (0, 0). Půdorys s dírou (dvůr) nebo užší než 0,8 mm střechu nemá. Sedlová nad půdorysem do L je jeden hřeben přes
  obalový obdélník, ne dva – v měřítku to nevadí.
- **Odchylka od zadání:** střecha nižší než 0,8 mm v tisku se nezplošťuje, ale zvedá na 0,8 mm. Při 1 km na 200 mm
  vychází střecha domu na 0,6 mm a jinak by ji v Táboře mělo 3 domy z 982 (teď 547); výška domu tím stoupne nejvýš o
  ~0,3 mm. Svah 0,8 mm nad domem 2,5 mm širokým je ~33°, čtyři vrstvy po 0,2 mm.
- Výsledek: `notes.roofs` (šikmé střechy na budovách a částech) a `notes.towers`; stránka je říká ve faktech.
- Volba na stránce: **Střechy** – Šikmé u domů / Jen podle dat / Ploché (`roofs`: houses/data/flat v `CHOICES`,
  texty `map.c.roofs`, `map.o.roofs.*`, `map.c.roofs.hint`).

| vstup (1 km, 200 mm) | budov | střech | věží | stavba |
|---|---|---|---|---|
| Praha, Staroměstské nám., Sleek, Šikmé u domů | 1 144 | 641 | 72 | 3,5 s (215 000 trojúhelníků) |
| totéž, Miniatura | 1 144 | 641 | 72 | 5,7 s (357 000) |
| totéž, Jen podle dat | 1 144 | 177 | 72 | 2,8 s |
| Tábor, Sleek, Šikmé u domů | 982 | 547 | 3 | 1,8 s (102 000) |
| Tábor, Miniatura | 982 | 547 | 3 | 2,1 s |
| Tábor, Jen podle dat | 982 | 10 | 3 | 1,1 s |

V Táboře má `roof:shape` 20 budov z 982, `building:levels` 500, `building:part` 0, `man_made=tower` 3, kostely 3 –
proto výchozí sedlová u domů. Stažení s novým dotazem: Praha 4,7 s (3,8 MB), Tábor 1,5–13 s (1,7 MB).

**Pořadí Overpass:** `overpass-api.de` → `overpass.openstreetmap.fr` → `overpass.kumi.systems`; cokoli jiného než
200 s JSON a prvky (500, 504, HTML, prázdný výsledek s `remark`) = hned další server; odpověď každého serveru jde do
logu i do `timings.failed_why` souboru. User-Agent jde na všechny (Francouzi bez něj vracejí 403).

**Testy:** fixtura má navíc kostel (18 m) s věží jako `building:part` (42 m, pyramidal), kapli s věží jako bod a dům
s valbovou střechou (`roof:height` 4) – 8 budov, 2 střechy, 2 věže, výška 4 + 42·k. Nový test střech: objem Ploché >
Jen podle dat > Šikmé u domů, počty střech 2/1/0, věže stojí vždy, dotaz má `building:part` a `node["man_made"="tower"]`.
Testy mají vlastní cache (`MapData::$root` → `storage/framework/testing/maps`), vývojová cache testy přežije.

**Neověřeno:** nic z toho se netisklo (sklon střech, špičky věží 1–3 mm); věže bez údaje o výšce jsou odhad;
Praha má 72 „věží“ (části s jehlanem, kostelní věže, komíny jako `man_made=tower`) – po tisku posoudit, zda komíny
nevynechat (`tower:type=chimney`).

## 8. Kolo 3 (10. 10. 2026 večer): panel nastavení po Romanově snímku (340 px)

1. **Překryv u Střech** – příčina: sdílený styl `[data-when] { max-height: 20rem }` (app.css, nástroje session 0)
   omezí každý podmíněný blok na 320 px a přetékající obsah se kreslí přes další blok. Blok „jen město“ (výška budov,
   silnice, střechy) byl na telefonu vyšší. Teď má každý podmíněný blok `!max-h-none` (map.ts přepíná `hidden`, ne
   `is-off`, takže sbalení funguje dál) a tlačítka i nápověda jsou běžné bloky (`flex-wrap`, nápověda `<p>` pod nimi).
   Popisky střech zkrácené: Šikmé u domů / Podle dat / Ploché. Ověřeno snímkem při 340 px (headless Chrome).
2. **Silnice jednou**: volba **Silnice a cesty: Vyvýšené (druhá barva) / Zapuštěné / Žádné** (`roads`: raised/sunk/none),
   přepínač `roads_on` zrušen (stará uložená mapa s `roads_on=false` → `none` v `clean()`). „Žádné“: město nemá
   díl v barvě silnic (`partsOf`, barvy na stránce, jedna výměna), žádné varování `no_roads`; krajina: vyvýšené
   +0,6 mm, zapuštěné −0,6 mm do reliéfu, žádné nic.
3. **Bloky nastavení** (nadpisy `legend.lbl` jako u ostatních nástrojů): Styl → **Podklad** (velikost, výška podkladu,
   rám + šířka a název) → **Budovy** (výška bez údaje „skutečné metry“, střechy) / u krajiny **Reliéf** (převýšení,
   obce) → **Co na mapě** (silnice a cesty, voda, železnice, zeleň, každé s nápovědou pod sebou). Jednotky mm, výška
   budov m, převýšení ×.
4. **Bílé plochy v náhledu** nejsou díry: 1 500 náhodných bodů nad reálnou Prahou 1 km má vždy povrch (podklad 4,0,
   silnice 4,6, voda 3,2, koleje/zeleň 3,6, budovy výš), manifold hlásí uzavřené těleso bez chyby. Je to barva
   podkladu `#e8e4d8` (světlá béžová) z `regions`; náměstí a plochy bez budov jsou podklad. Kdyby měla být tmavší,
   stačí změnit výchozí `COLORS['base']` (a test `designColors`).
5. **Fakta** v km: „16,3 km silnic“ (i v náhledu místa), `Intl.NumberFormat` s jedním desetinným místem.

Testy: stránka ověřuje pořadí bloků a tři volby silnic (žádný `roads_on`); nový test „Žádné“ (roads_m 0, jedna
výměna, díly base+buildings, bez varování, starý přepínač → none). Nic se dál netisklo.

## 9. Kolo 4 (13. 10. 2026): jedno uzavřené těleso pro farmu

**Co se stalo.** Roman poslal na farmu `map-vaclavske-namesti-150.stl` (1 km na 150 mm, 148 430 trojúhelníků) a farma
ho odmítla: 16 636 otevřených hran, 17 486 těles, pymeshfix neopravil. Reprodukováno lokálně na cache Václavského
náměstí (`storage/app/maps/osm/af0d648a…`): `trimesh` po svaření vrcholů hlásil 13 423 hran se čtyřmi stěnami a
14 677 „těles“.

**Příčiny** (všechny v tom, jak se sjednocení tisíce dílů čte jako STL):

1. **Mikrosegmenty 1e-8 mm.** Clipper (CrossSection) počítá na mřížce 1e-8 mm; po offsetech a booleovských operacích
   zůstávají v obrysech úsečky 1–4·1e-8 mm. Manifold je vytáhne do trojúhelníků (8 428 z 56 300 u Prahy 500 m),
   které ve float32 STL mají dva vrcholy na stejném místě. Slicer i farma vrcholy svaří, trojúhelník zdegeneruje a
   jeho hrany mají tři stěny. `Manifold.simplify` je neodstranil.
2. **Dotyky bez překryvu.** Silnice těsně u zdi (`roads − footprint`), nízký dům u vyššího (`shape − footprint`), rám
   u desky, střecha na zdech, střechy sousedů na společné zdi: stěny v jedné rovině, hrany na jedné přímce. Manifold
   dá topologicky správný výsledek s dvěma kopiemi vrcholu; po svaření podle polohy má hrana čtyři stěny.
3. **Střecha jako extruze se `scale_top = (1, 0)`** má nahoře zdegenerovaný uzávěr (všechny vrcholy na hřebenu): plátky
   nulové plochy, po svaření hrany se čtyřmi stěnami přímo na hřebeni.

**Řešení** (`map_tool.py`, konstanty `OVERLAP 0.02`, `SINK 0.05`, `GAP 0.05`, `EPS 0.002` mm):

- `_clean(cs) = cs.simplify(EPS)` po každém offsetu/booleanu před extruzí (pásy budov, silnice, koleje, voda, zeleň,
  rám, text, půdorys střechy).
- Vyvýšené díly se **překrývají o vlásek**: pásy budov `offset(+OVERLAP)` (do vyššího souseda i přes roh, kde se
  dotýkaly), vyvýšené silnice `offset(+OVERLAP)` do zdí, budovy i silnice začínají `SINK` pod horní plochou desky,
  rám přesahuje `OVERLAP` do desky, název je `SINK` zapuštěný do rámu. Co se do desky **vrývá** (koleje, voda, zeleň),
  drží `GAP` od budov, silnic i od sebe (`away`), takže žádné dvě stěny neleží v jedné rovině.
- Zbytek po odečtení vyššího souseda projde znovu otevřením `_no_slivers` (vlasové proužky pryč).
- **Střechy jinak**: `_roof` vrací jen plán (prstenec + OBB), `roof_solids` je staví až když jsou pásy hotové: hranol
  půdorysu (`+OVERLAP`, oříznutý na obrys pásu zmenšený o 0,01 mm, takže pata nikdy nekouká) řezaný rovinami přes
  hřeben (`trim_by_plane`): sedlová dvě, valbová čtyři se stejným sklonem, jehlanová čtyři do bodu. Hřeben i okapy
  ve stejné výšce jako dřív; žádný zdegenerovaný uzávěr.
- **Export** (`closed_mesh`): vrcholy ve float32 svařené, trojúhelníky se dvěma stejnými vrcholy a „ploutve“ (dva
  trojúhelníky na týchž třech vrcholech proti sobě) vyhozené, spočítané hrany bez právě dvou stěn a počet těles
  (union-find). Když výsledek není uzavřený, zkusí se ještě `model.simplify(0.005)`. Do `notes.mesh` jde
  `{closed, bad_edges, shells, dropped}`, při problému varování `open_mesh`.

**Výsledek lokálně** (farm_tool.py prepare, tj. přesně farma):

| mapa | před: trojúhelníky / hrany 4 stěn / těles | po: trojúhelníky / otevřené hrany / těles | stavba |
|---|---|---|---|
| Václavské nám. 1 km / 150 (Romanův soubor na serveru) | 148 430 / 16 636 otevřených hran / 17 486 | 98 714 / 0 / 1, watertight, bez opravy | 2,8 → 5,1 s |
| Praha centrum 1 km / 150 | 108 258 / 13 423 (+16 716 zdegenerovaných) / 14 677 | 74 720 / 0 / 1 | 2,2 → 3,6 s |
| Praha centrum 500 m / 150 | 56 300 / 6 786 (+8 674) / 7 820 | 40 700 / 0 / 1 | 1,2 → 2,0 s |

Stavba je o 1–2 s delší (řezy rovinami u ~500 střech), soubor o 13–30 % menší.

**Test** (`test_a_real_city_and_a_framed_landscape_are_one_closed_body_the_farm_takes`): fixture
`tests/fixtures/maps/vaclavske.json.gz` (skutečný Overpass výpis Václavského náměstí 1 km, 23 283 prvků, 366 kB
gzip; `fakeServices('vaclavske')` ho rozbalí), město 1 km / 150 mm (> 900 budov, > 300 střech) a krajina 5 km / 120 mm
s rámem a názvem „Krkonoše“ (nakreslený kopec; reálné dlaždice Krkonoš test nemá, uzavřenost reliéfu na datech
nezávisí): `notes.mesh.closed`, `shells 1`, bez `open_mesh`; pak `PythonPrintPreparer::prepare` + `ModelValidator::judge`
jako farma: `wasWatertight`, bez opravy, 0 otevřených hran, 1 těleso, žádná chyba ani varování.

**Neověřené:** tisk. Mapy s obcemi/zelení přes celé okno (krajina) mají `grid_mask`, ne booleany, takže se jich změna
netýká. Miniatura bez rámu: budovy u zaoblených rohů mohou desku přečnívat (jako dřív).


## 10. Přesný model místa z měření ČÚZK (5. 12. 2026, `feature/map-measured`)

Třetí druh mapy na `/tools/map`: **„Přesný model místa“** (`type: place`, na stránce první a předvolený). Dům, ulice
nebo náves podle měření státní správy: skutečné střechy, stromy, cesty a voda. Mimo Česko, nebo když ČÚZK neodpovídá,
postaví se mapa starou cestou z OpenStreetMap (oddíly 1–9, beze změny) a stránka to řekne.

### Jak to funguje

1. **Místo.** Hledání vrací nejdřív adresy z RÚIAN (`MapCuzk::addresses`: „Akátová 435 Štěnovice“), pak Nominatim jako
   dřív; jdou i souřadnice. Náhled okna je letecký snímek ČÚZK; klik do snímku posune střed.
2. **Data stahuje PHP** (`app/Domain/Tools/MapCuzk.php`), Python na síť nesahá. Výšky povrchu (DMP 1G) a terénu
   (DMR 5G) jako F32 TIFF po 0,5 m, ortofoto, obrysy budov (RÚIAN + ZABAGED včetně kůlen), cesty, toky a vodní plochy
   (ZABAGED). Dlaždice nejvýš 2048 px, nejvýš 4 dotazy za sekundu, časové limity, mezipaměť
   `storage/app/maps/cuzk/<hash>` 30 dní (okno 250 m asi 1 MB, 1 km asi 35 MB). Chyba = `MapDataUnavailable('cuzk_down')`
   a `BuildMap` přejde na OSM (`notes.method: 'osm'`, `notes.fallback`).
3. **Stavba** (`engines/python/map_measured.py build <params.json> <out.stl>`), fáze pro stránku: čtení, střechy,
   památky, cesty, stromy, síť, těleso, zápis. Střechy z měření (rovná / sedlová / valbová, jinak přímo změřený
   povrch), stromy z rozdílu povrch − terén, cesty a voda zapuštěné 0,4 mm, podstava 3 mm. Vše se sjednotí
   (manifold3d) do **jednoho uzavřeného tělesa**.
4. **Výstupy:** `model.stl` (jedno těleso, jedna barva: to se tiskne a objednává), `model.stl.design.3mf` (pět dílů
   s barvami po způsobu Bambu/Orca: podklad, cesty, voda, domy, stromy; ke stažení pro vlastní vícebarevnou tiskárnu),
   `model.stl.top.png` (obrázek shora). Trojúhelníky STL jsou seřazené podle toho, co ukazují, a `notes.groups`
   (`part, from, to, hex`) říká prohlížeči, jak je obarvit: návrh na stránce je barevný, soubor jednobarevný. Stránka
   píše: „Tiskneme v jedné barvě; barvy v návrhu ukazují, co je co.“
5. **Objednávka** jako u ostatních nástrojů (`stage.go` → `/?open=<uuid>`).

### Volby na stránce

Okno 150 / 250 / 500 / 750 / 1000 m nebo **Vlastní** (6. 12. 2026, `feature/map-side-free`: celé metry 150–1 500,
krok pole 10 m; server hodnotu v rozsahu nechá, mimo něj ji ořízne, `MapBuilder::OWN_SIDE` / `ownSide()`; jen jedno okno,
díly složené mapy dál 150 / 250 / 500 m; totéž v nabídkách obchodníků); deska 180 / 250 / 350 mm; převýšení terénu
1× / 1,5× / 2× (domy a stromy zůstávají v poměru); stromy ano/ne; památky ano/ne; název (pruh 12 mm před mapou
s vystouplým písmem, mapa je pak o 12 mm kratší).

Proč nejvýš 1,5 km (měřeno 6. 12. 2026 na PC, deska 180 mm, stromy, bez památek; stažení ČÚZK + stavba
`map_measured.py`, špička paměti procesu): Plzeň centrum 1 km 27 + 27 s, 2,0 GB; 1,5 km 39 + 39 s, 2,7 GB; 2 km
49 + 54 s, 3,7 GB; Praha Staré Město 2 km 52 + 57 s, 3,8 GB (985 k trojúhelníků barevného souboru); Kvilda (les) 2 km
34 s stavba, 3,1 GB. Čas je i u 2 km daleko pod limity fronty (BuildMap 1 500 s, `buildMeasured` 540 s), rozhoduje
paměť: server má 16 GB sdílených se vším (slicery, generování, dvě práce fronty naráz), 1,5 km přidá proti dnešnímu
1 km asi 0,7 GB, 2 km skoro 2 GB. Počet buněk tiskové sítě na rozsahu nezávisí (deska/670), roste jen práce nad
rastrem 0,5 m a počet domů.

### Jak je soubor lehký a co to stojí (měřeno)

- Buňka sítě `max(0,3 mm; deska/670)`: 180 mm → 0,3 mm, 350 mm → 0,52 mm.
- „Čtverce“: rovné kusy podkladu, cest, vody a ploch schovaných pod domy a stromy se skládají z bloků 2–16 buněk
  (odchylka nejvýš 0,02 mm viditelně, 0,2 mm pod domy). Hrany domů, cest a vody se neředí vůbec.
- Stromy se ředí (`Manifold.simplify`, 0,05 mm). Domy, podklad a cesty kvadrikou nikdy.
- Útušice 250 m / 180 mm: plná síť 751 674 trojúhelníků → 322 968 (43 %); průměrná odchylka 0,006 mm, 99 % bodů pod
  0,10 mm, 0,075 % bodů nad 0,2 mm (jen ve stromech). Samotné čtverce: 0,002 mm průměr, nejvýš 0,08 mm.
  Ředění stromů 0,1 mm by ušetřilo dalších 8 %, 0,15 mm už dělá hrany se 4 stěnami: zamítnuto.
- Plzeň 1 km / 350 mm: proti síti 0,3 mm bez ředění (3 039 950 trojúhelníků, 152 MB) má výsledek 946 804 (31 %,
  47 MB). Cena: průměrná odchylka 0,11 mm, medián 0,008 mm, 8,9 % bodů se liší o víc než 0,2 mm (hrany stěn a korun
  posunuté nejvýš o půl buňky, tj. 0,26 mm). Síť 0,3 mm se čtverci by měla 2,34 mil. trojúhelníků a 117 MB (a barevný
  návrh přes hranici 2 mil., do které web čte barvy 3MF): proto buňka roste s deskou.
- Soubor se píše v jednoduché přesnosti; vrcholy, které v ní splynou, se spojí a zdegenerované trojúhelníky vyhodí
  ještě před kontrolou uzavřenosti (Plzeň měla po svaření u čtenáře 56 hran se 4 stěnami, teď 0).

### Památky (`app/Domain/Tools/MapMonuments.php`)

Kostel, věž, sloup: prvky OSM s položkou Wikidata v okně (Overpass), u nich fotografie z Wikimedia Commons (P18),
pořadí podle známosti (počet odkazů na Wikipedii). Model se dělá jednou: fotografie → čistý obrázek (Gemini) → Tripo
(40 kreditů, bez textury) → `mesh_tool.py normalize` → knihovna `storage/app/maps/monuments/<Qid>/model.stl + meta.json`.
Příště se bere z knihovny zadarmo. Na mapu se položí na skutečný půdorys (8 poloh, vybere se nejlepší shoda se
změřeným povrchem) a nahradí změřenou střechu. **Nikdy Google Maps / Street View / Google 3D.**
Stropy: `per_map` 2 nové na mapu (nejznámější první), `per_day` 6 za den, čekání nejvýš 420 s, po neúspěchu se
památka 14 dní nezkouší. Když cokoli selže, zůstane změřená střecha a mapa se postaví. Volání se zapisují do
`ai_calls` (`AiUsage::record`).

### Přepínače (`config/maps.php`)

| .env | výchozí | co dělá |
|---|---|---|
| `MAP_MEASURED` | true | false = „místo“ se staví starou cestou z OSM |
| `MAP_MONUMENTS` | true | false = žádné památky (ani z knihovny) |
| `MAP_MONUMENTS_PER_MAP` | 2 | kolik nových modelů smí vzniknout pro jednu mapu |
| `MAP_MONUMENTS_PER_DAY` | 6 | kolik nových modelů za den celkem (0 = jen knihovna) |
| `MAP_MONUMENTS_WAIT` | 420 | kolik sekund smí stavba mapy čekat na nové modely |
| `MAP_MONUMENTS_RETRY_DAYS` | 14 | za kolik dní se neúspěšná památka zkusí znovu |
| `GEMINI_IMAGE_MODEL` | gemini-2.5-flash-image | model pro čistý obrázek památky |

Příkaz pro zkoušku a pro vložení hotového modelu do knihovny (na tabulky webu nesahá):
`php artisan matplace:map-place <lat> <lon> <okno m> --plate=180 --ground=1.5 [--library|--monuments] --out=<složka>`,
`php artisan matplace:map-place --keep=Q1124051 --stl=<soubor> --name="…"`.

### Server potřebuje

Python balíky jako dosud (numpy, scipy, Pillow, trimesh, manifold3d, fontTools); `manifold3d` musí umět
`Manifold.simplify` a `reserve_ids` (řada 3.x; **verzi na serveru je třeba ověřit**). Ven: `ags.cuzk.cz`,
`overpass-api.de`, `www.wikidata.org`, `commons.wikimedia.org`, Gemini, Tripo. Fronta: `BuildMap` má časový limit
900 s (pracovník fronty `interactive` nesmí mít kratší). Disk: mezipaměť ČÚZK (viz výše), knihovna památek asi
60–110 MB na památku včetně `raw.glb`.

### Čísla z ostrých běhů produktovou cestou (lokálně, Windows, 5. 12. 2026)

| místo | stažení / stavba | trojúhelníky | STL | návrh 3MF | rozměr | měřítko |
|---|---|---|---|---|---|---|
| Útušice E42, 250 m / 180 mm ×1,5 | 6,8 s (poprvé) / 6,2 s | 322 968 | 16,1 MB | 4,9 MB (513 366) | 180 × 180 × 30,1 mm | 1 : 1 400 |
| Štěnovice, Akátová 435, 250 m / 180 mm ×1,5 | 6,0 s / 7,4 s | 390 438 | 19,5 MB | 6,3 MB (668 912) | 180 × 180 × 31,3 mm | 1 : 1 400 |
| Plzeň centrum, 1000 m / 350 mm ×1,5, tři památky | 58 s (poprvé) / 24,9 s | 984 696 | 49,2 MB | 18,7 MB (1 843 926) | 350 × 350 × 39,7 mm | 1 : 2 900 |

Všechny tři: uzavřené, 0 špatných hran, 1 těleso. Plzeň s katedrálou sv. Bartoloměje (Q1124051) a morovým sloupem
(Q15935721), vloženými do knihovny ručně, a s Velkou synagogou (Q1548449), kterou nástroj udělal sám (fotografie
z Commons → obrázek → Tripo, 40 kreditů, 110 s; shoda s půdorysem 0,67, vrchol 42,9 m, skutečných 45 m).
Měření odlehčení výše je z běhu se dvěma památkami (946 804 trojúhelníků). Kontaktní listy (letecký snímek | barevný návrh | předloha): `C:\tmp\map_tool\*_sheet.jpg`.
Kontrolní řez Útušic v OrcaSlicer 2.x (Kobra S1 0,4, 0,20 mm Standard, PLA, výplň 15 %): 7 h 44 min, 201 g, 150 vrstev.

**Průchod prohlížečem** (Playwright, lokální server, vlastní prázdná databáze; snímky `C:\tmp\map_tool\walk\`):
hledání „Akátová 435 Štěnovice“ → adresa z RÚIAN první → okno 250 m, letecký náhled za 1,7 s → „Vytvořit mapu“ →
fáze na tlačítku (stahuji půdorysy… stavím střechy… spojuji… zapisuji) → barevný návrh s legendou a větou o jedné
barvě → „Spočítat cenu a možnosti tisku“ → kalkulace (168 × 180 × 29 mm s pruhem názvu, 3 h 50 min, 168 g, orientačně
480 Kč). Od stisku po návrh asi 40 s (z toho ~30 s stahování včetně dotazu na památky), bez chyb v konzoli.
Pracovník fronty musí brát frontu `interactive`.

### Testy (`tests/Feature/MapMeasuredTest.php`, bez sítě)

Uložená data okna 150 m v Útušicích (`tests/fixtures/maps/cuzk`, 695 kB). Pět testů: jedno uzavřené jednobarevné
těleso + pětibarevný návrh + verdikt farmy; mimo Česko / výpadek ČÚZK → stará cesta; památka vznikne jednou, je
v knihovně a leží na půdorysu; stropy a neúspěch nechají změřenou střechu; stránka ve třech jazycích, letecký náhled,
hledání adresy.

### Co není ověřené a slabá místa

- Tisk. Server (verze manifold3d, rychlost, dostupnost ČÚZK ze serveru). Zápis do `ai_calls` (lokálně není databáze).
- Zpevněné plochy (dvory, parkoviště) jsou zelené jako podklad; nízké sklony střech vyjdou jako rovné; řadové domy
  bez dělení v RÚIAN splývají; les je plný blok s korunami.
- Katedrála z knihovny má vrchol 86,5 m (skutečná věž 102 m): výška se bere z měřeného povrchu po 0,5 m.
- Mapa 1 km má 47 MB: prohlížeč ji načte, ale na telefonu to trvá.
- Texty pod stránkou (SEO, časté otázky) popisovaly jen město a krajinu z OSM: opraveno v kole 2 (oddíl 11).

## 11. Kolo 2 (5. 12. 2026): mapa z dílů, zdroj fotek památek, opravy před nasazením

### Mapa složená z dílů (`app/Domain/Tools/MapVillage.php`)

Zákazník u „Přesného modelu místa“ volí rozsah (`area`): jedno okno (jako dosud), **celá obec z dílů** (`village`),
nebo **obdélník z dílů** (`rect`, 1–4 × 1–4 kolem zvoleného místa). Díl ukazuje 150, 250 nebo 500 m a tiskne se na
desku 180/250/350 mm; všechny díly mají jedno měřítko a jednu nulovou výšku.

- **Co je „celá obec“.** Hranice obce z RÚIAN (vrstva 12) je katastrální území i s poli a lesy (Útušice asi 4 × 8 km),
  to by byly stovky dílů. Proto se bere **zastavěná část**: definiční body budov z RÚIAN (vrstva 2) uvnitř hranice,
  z nich skupina domů nejblíž zvolenému místu (buňky 100 m, spojené i přes jednu prázdnou). Mřížka se zkusí v 16
  posunech po čtvrtině dílu; vyhraje ta s nejméně díly, která drží aspoň 90 % domů skupiny (díl s méně než 5 domy
  se netiskne, díl se zvoleným místem vždy). Samota za humny díl nedostane.
- **Strop.** Nejvýš 16 dílů na jednu mapu (`MapVillage::MAX_TILES`); větší obec dostane větu, ať zvolí 500 m na díl
  nebo obdélník. Limit map za den se počítá jednou za celou mapu.
- **Jak k sobě díly sedí.** Roh mřížky leží na celém bodu měření (0,5 m), každý díl se stáhne s lemem 20 m a staví se
  i s lemem; lem se odřízne až z hotového tělesa rovinou přesně po mřížce. Společná nula = nejnižší bod terénu všech
  dílů. Co by v každém dílu vyšlo jinak, se v režimu dílu dělá stejně: stromy lesa stojí podle polohy v celé oblasti,
  dům přes řez se staví „jak byl změřen“ (bez proložené střechy, v obou dílech stejně), obrysy se kreslí na širší
  plátno (o domě se rozhoduje podle celého domu) a jejich rohy leží na celých bodech jemného rastru.
- **Díl** je samostatné uzavřené těleso (vlastní `ModelFile`, `tool_params.village` = mapa, `tile` = „B3“), zespodu
  má zapuštěné označení 0,4 mm (sloupec písmenem od západu, řada číslem od severu). Hrany jsou rovné: díly se
  pokládají k sobě nebo lepí. Zámky ani kolíky nejsou.
- **Návrh** ukazuje celou složenou mapu v barvách (lehčí stavba 150 buněk na díl, mezi díly 1 mm mezera), pod ní
  seznam dílů, cena všech dílů dohromady a tlačítko „Objednat N dílů“.
- **Objednávka** (stav kola 2; od kola 3 je to JEDNA zakázka, viz oddíl 12) = vzor série z trofejí: jedna zakázka na díl (`OrderService::create(... 'series' => true)`), poznámka
  říká mapu, díl a kolikátý z kolika. Cena = každý díl běžným odhadem před řezem (`quoteForFile`), stránka ukáže součet.
  **Slabina:** N samostatných zakázek, plateb a zásilek. Správné řešení je rodičovská zakázka s díly jako u velké sochy
  (`GiantPrints`, „díly = dětské zakázky“): jedna platba, jedna zásilka. To je práce na další kolo.
- **ČÚZK:** na díl 2 výškové rastry do 580 × 580 bodů, snímek, 9 vrstev; hranice obce a body budov jednou za obec.
  Mezi dotazy je pauza jako u jednoho okna, všechno se drží 30 dní (druhá stavba téže obce nestahuje nic).
- API: `POST /api/tools/map/{uuid}/tiles/quote`, `…/tiles/order` (za bránou nástroje); náhled `preview` u složené mapy
  vrací letecký snímek s mřížkou a `X-Map-Meta {tiles, cols, rows, assembled, village, scale}`.
- Příkaz: `php artisan matplace:map-place <lat> <lon> 250 --village` nebo `--rect=2x1` (díly do `<out>/tiles`).

### Útušice jako celá obec (250 m na díl, deska 180 mm, lokálně)

- **10 dílů** v mřížce 4 × 4 (A1 B1 / A2 B2 C2 D2 / A3 B3 C3 / B4), drží 290 z 306 domů skupiny; složená mapa
  720 × 720 mm, měřítko 1 : 1 400, společná nula 320,66 m; 418 domů se střechou (i kůlny a stodoly), 6 558 stromů.
- **3 387 896 trojúhelníků** a **169,4 MB** dohromady; díl 245 000 až 486 000 trojúhelníků, 12 až 24 MB, výška
  30 až 53 mm (obec je ve svahu), stavba dílu 6,5 až 10 s. Každý díl uzavřený, 1 skořepina, 0 špatných hran.
- **Celá stavba 130 s** s měřením už staženým (první běh se stahováním 172 s); obrázek celé mapy pro stránku
  449 050 trojúhelníků.
- **Shoda sousedů na společné hraně** (12 dvojic, oba díly postavené i s lemem a porovnané přímo na řezu, bod po
  0,05 mm): největší rozdíl výšky **0,14 mm** (B2|C2, v jednotlivých bodech: přes 0,05 mm je nejvýš 0,4 % délky hrany), u 9 dvojic do
  0,06 mm, průměr všech do 0,0006 mm, 99 % bodů do 0,02 mm. Před opravami to bylo až 3,4 mm (velký dům přes řez
  dostal v každém dílu jinou střechu; stodola známá jen z mapy ZABAGED v jednom dílu chyběla; okraj silnice
  o jednu buňku jinde).
- Přehled: `C:/tmp/map_tool/utusice_village_sheet.jpg` (letecký snímek s mřížkou | složený návrh).

### Fotky památek: autor a licence (`MapMonuments`)

U každé památky se z Wikidat berou všechny fotky (P18, nejvýš 4) a z Wikimedia Commons (`imageinfo/extmetadata`)
autor, licence a adresa stránky souboru. Použije se první fotka, jejíž licence dovoluje upravené dílo k prodeji
(ne -ND, ne -NC, ne „all rights reserved“, ne neznámá; od kola 3 ani CC BY-SA, viz oddíl 12); když žádná není, památka zůstane se změřenou střechou.
Údaj se uloží do `meta.json` knihovny (`credit {author, licence, licence_url, url, derivatives}`), jde s modelem do
`notes.monuments[].credit` a stránka ho vypíše pod návrhem s odkazem na Commons. Model z knihovny, jehož fotka
úpravy nedovoluje, se nepoloží. Doplnění starých záznamů: `php artisan matplace:map-place --credits` (nic negeneruje).
Lokální knihovna doplněna: synagoga (Norbert Aepli, CC BY 2.5), památník (Mister No, CC BY 3.0), pomník Kopeckého
(Palickap, CC BY-SA 4.0). Katedrála a morový sloup jsou vložené ručně, fotku nemají.

### Opravy před nasazením

- Texty pod stránkou, úvodní věta a časté otázky (cs/en/es) popisují všechny tři druhy mapy; bez ceny v textu.
  Popisky tří obrázků zůstaly (obrázky jsou město a krajina).
- Druh nalezeného místa „address“ se překládá (`map.kind.address`).
- Měřítko: jedno pravidlo `MapBuilder::scaleOf` (dvě platné číslice) v náhledu, na stránce i v modelu; pod polem
  pro název je věta, že pruh s názvem (12 mm) je před mapou a měřítko platí pro mapu samotnou.
- Barvy návrhu: barvy se do prohlížeče dávaly jako sRGB tam, kde čeká lineární světlo, proto byly bledé. Převod je
  jen ve skriptu mapy, prohlížeč ostatních nástrojů se nezměnil.
- Podmínky farmy (`farm.terms.items`, cs/en/es): přidána věta o datech ČÚZK (CC BY 4.0). Verze podmínek je hodnota
  v nastavení farmy (`terms_version`, mění ji admin); kód její změnu při úpravě textu nevyžaduje, dřívější doplnění
  (video, platba kartou) ji taky neměnila. Neměněno.

### Čas tisku: odhad na stránce proti řezu

- **Lokální stránka kalkulace** (3 h 50 min, 168 g, 480 Kč u Štěnovic) není řez: lokálně běží náhradní řezač
  (`ENGINE_SLICER=fake`), číslo je jeho vzorec. Na produkci „Přesný výpočet“ řeže Orcou.
- **Kontrolní řez** (Orca, profily aplikace `engines/orca/profiles`: Kobra S1 0,4, standard 0,20 mm, 2 stěny, 5 horních
  a 3 spodní vrstvy, mřížka 15 %): Útušice 180 mm **7 h 44 min, 201 g**. Totéž ukáže kalkulačka na produkci a totéž
  vyjde farmě při řezu po zaplacení (plus přepisy tiskárny z databáze produkce, které odsud nejsou vidět).
- **Odhad před řezem**, ze kterého se počítá závazná cena zakázky (`PreSliceQuote`, vzorec z 317 zakázek farmy):
  týž model **198 až 209 g** (sedí) a **4 h 33 min až 5 h 21 min** podle podílu podpěr, tedy o 31 až 41 % méně času,
  než kolik tisk potrvá. S lokálními sazbami 530 až 590 Kč proti 680 Kč z řezu: rozdíl pod hranicí 30 %, po které
  zakázka čeká na obsluhu (`farm.quote.hold_percent`), takže by se tiskla za nižší cenu.
- **Proč:** vzorec je naladěný na figurky; mapa je plochá deska se stovkami malých stěn (domy, stromy) a velkou horní
  plochou. Čas dělá povrch, ne výplň: výplň 10 % bez podpěr dá 7 h 17 min / 173 g, 4 horní vrstvy s gyroidem
  8 h 18 min / 164 g.
- **Návrh (nezměněno, sdílené výchozí hodnoty zůstaly):** (1) pro soubory nástroje mapa násobit minuty odhadu
  1,5× (nebo vlastní koeficient ve `farm.quote.minutes`), (2) výplň 10 % pro mapy (o 28 g méně), (3) podpěry u map
  vypnout (model nemá převisy; odhad pak nepočítá s polovičním podílem podpěr).

### Testy

`tests/Feature/MapVillageTest.php` (4): mřížka a názvy dílů, obec = domy kolem místa + strop + mimo Česko, dva díly
ze smyšleného měření (`tests/fixtures/maps/cuzk/synth.py`: výšky jsou funkcí místa, dva domy a strom stojí na řezu)
se na hraně shodnou do 0,02 mm, cena a série zakázek. `MapMeasuredTest` (7): navíc autor a licence fotky,
fotka -ND se přeskočí, památka bez volné fotky zůstane se změřenou střechou.

### Co není ověřené

- Tisk dílů a jejich slícování na stole (tolerance tiskárny, sloní noha na spodní hraně). Server.
- Obec ve svahu má tlusté díly: nula je společná, takže díl na kopci nese pod sebou celý výškový rozdíl
  (Útušice 30 až 53 mm). Pomůže převýšení 1×; dutý spodek nebo nula po dílech s podložkami je návrh na další kolo.
- Zpevněné plochy jsou stále zelené (ZABAGED 115, 123 nezapojeny). Vyřešeno v kole 3 (oddíl 12).

## 12. Kolo 3 (5. 12. 2026): odhad a tisk map, jedna zakázka na složenou mapu, barvy podle skutečnosti, poskytovatel dat

Vše se týká jen druhu „Přesný model místa“ (měřená cesta). Mapa z OpenStreetMap (město, krajina, místo v cizině) se
nezměnila: ceny, tisk ani barvy.

### 1. Odhad času a tisk měřené mapy

- **Odhad před řezem × 1,5** (`PreSliceQuote`, `config farm.quote.map_minutes_factor`, env `FARM_QUOTE_MAP_MINUTES`,
  nikdy pod 1): jen pro soubor, který `MapBuilder::isMeasured()` pozná jako měřenou mapu. Gramy se nenásobí.
  V `inputs.map_factor` je vidět, že se násobilo.
- **Tisk: výplň 10 %, podpěry vypnuté** (`MapBuilder::PRINT` = síla `low`, podpěry `off`). `OrderService::create`
  i `quoteForFile` to u měřené mapy nastaví vždy, ať přijde z formuláře cokoli; odhad nepočítá podíl podpěr.
  Sílu „low“ = 10 % bere z nastavení farmy (`strengths`), řez pak jde běžnou cestou zakázky.
- **Čísla** (lokálně, vzorec bez přepisů produkční databáze, Kobra S1): Útušice 180 mm dříve 5 h 23 min / 209 g,
  teď **6 h 19 min / 166 g**; kontrolní řez Orcou z kola 2 (10 %, bez podpěr) dal 7 h 17 min / 173 g, tedy odhad je
  ještě o 13 % kratší a o 4 % lehčí. Štěnovice 6 h 08 min / 158 g, Plzeň 600 m na 250 mm 11 h 13 min / 297 g
  (`C:/tmp/map_tool/round3/final/quotes.txt`). Nový řez s novým nastavením se nedělal.

### 2. Složená mapa je jedna zakázka

- Soubor složené mapy (rodič) nese své díly jako **kusy** stejně jako velká socha: `tool_params.parts`
  (`tile_01`…), `pieces` (název, značka dílu A1…, objem, povrch, trojúhelníky, rozměry), `parts_bbox`,
  `report.map` (mřížka) a soubory `parts/tile_NN.stl` vedle rodiče (pevný odkaz na těleso dílu, jinak kopie).
  `MapVillage::isCompositionFile()` to pozná; `OrderService::inPieces()` = velká socha nebo složená mapa.
- **Objednávka:** `MapVillage::order()` založí JEDNU zakázku na rodiče (`giant` = true, síla low, podpěry off,
  poznámka s počtem dílů, názvem, mřížkou a velikostí dílu). Zákazník vidí jednu zakázku, jednu cenu, jednu
  platbu a jedno doručení. Po zaplacení `GiantPrints::start()` udělá z dílů dětské zakázky (`F26-…-01`, druh
  `piece`), každá se řeže a tiskne zvlášť na stroji, který ji vezme. Strop 16 dílů a značky zespodu zůstaly.
- **Cena:** `MapVillage::quote()` = jeden odhad rodiče (`quoteForFile`): součet minut a gramů dílů
  (`PreSliceQuote::tileRows`, výplň 10 %, bez podpěr, × 1,5), balné a dny jako u sochy v kusech. **Bez zálohy**
  (socha má 60 %, mapa se platí celá). Na stránce zakázky jsou díly pod značkami A1, B2 a text o doručení je pro
  mapu (`giant_farm.map.*`, `farm.giant.days_map`); obrázek rozřezané sochy (`GiantMap`) se u mapy neukazuje.
- Stránka nástroje: tlačítko „Objednat mapu z N dílů“ pošle zákazníka rovnou na zakázku
  (`POST …/tiles/order` vrací `{quote, order: {url, tiles, note}}`).
- Pozor: jde cestou velké sochy, tedy i s jejími pravidly (schválení obsluhou tam, kde ho socha má, balné sochy).

### 3. Fotky památek: jen CC0, volné dílo a CC BY

`MapMonuments::free()` je teď seznam povolených: CC0, public domain (PD, PDM), CC BY. Vše ostatní se přeskočí, tedy
i **CC BY-SA**, GFDL, FAL, -ND, -NC a neznámé. Model z knihovny se položí jen tehdy, když licence jeho fotky projde
stejným pravidlem (zapsané `derivatives: true` nestačí). Autor a licence se dál ukládají a ukazují. V lokální
knihovně tím odpadl pomník Kopeckého (CC BY-SA 4.0); synagoga (CC BY 2.5) a památník (CC BY 3.0) zůstávají.

### 4. Barvy podle skutečnosti

Jednobarevné těleso k tisku se nemění (stejné stěny, střechy, stromy; trojúhelníků o 1 až 7 % víc, protože hranice
barev dělí rovné čtverce terénu; Štěnovice starým i novým strojem: objem 554 388 mm³ a povrch 100 308 mm² shodně).
Barevný návrh (obrázek na stránce a 3MF s tělesy) má místo pěti barev omezenou
paletu (`MapBuilder::DESIGN`, `PARTS` ve stroji):

| část | barva | odkud |
|---|---|---|
| `ground` tráva | #70a554 | snímek (zeleň) |
| `field` pole | #cdb978 | ZABAGED 138 orná půda, jen kus ≥ 3 000 m² bez vysokých věcí; snímek ho může potvrdit |
| `paved` zpevněná plocha | #a8a8a2 | snímek (šedá, bez zeleně) + ZABAGED 123 parkoviště |
| `roads`, `water`, `trees` | jako dosud | ZABAGED, výšky |
| `roof_red` / `roof_brown` / `roof_dark` / `roof_light` | #b2543a / #765244 / #545860 / #c4c4c0 | hlasování bodů střechy na snímku (odstín a sytost) |
| `monuments` | #d9cfb8 | zdi památky; její střecha (plochy otočené vzhůru) má barvu střechy ze snímku |

- **Opravy prototypu:** červené střechy v Plzni už nevychází světlé (hlasuje se po bodech, ne z průměru střechy);
  zpevněná plocha se bere jen tam, kde snímek není zelený, s vyhlazením a nejmenší velikostí plošky, zahrady proto
  zůstávají trávou; pole dává mapa ZABAGED, ne jen barva (zorané i zelené pole je pole); stín je „nerozhodnuto“ a
  vezme třídu nejbližšího rozhodnutého místa; stromy se nesázejí na žádný půdorys RÚIAN ani památky, takže památka
  není shluk stromů.
- **3MF:** těleso na třídu (jen ty, které na místě jsou; nejčastější třída země je deska, ostatní dvě ležící vrstvy
  0,8 mm, střechy podle barvy, památka zdi + střecha). Každé těleso má vlastní filament v barvě palety.
- `notes`: `ground_share`, `roof_colours`, `groups` (běhy trojúhelníků pro obrázek), `provider`, `no_data`.
- **Katedrála:** měření dává věži 72,6 m; výška vrcholu se bere z OSM (`height`) nebo z `meta.json` knihovny
  (`top_m`) a věž se nad kolenem protáhne. Lokálně `top_m: 102.3`. Na serveru je třeba doplnit:
  `php artisan matplace:map-place --keep=Q1124051 --stl=… --top=102.3` nebo ručně do `meta.json`.

### 5. Kdekoli v Česku + poskytovatel dat

Postaveno bez placených volání (jen ČÚZK; `--monuments` se nepouštělo, jen `--library`):

| místo | okno / deska | těleso | návrh 3MF | stavba | poznámka |
|---|---|---|---|---|---|
| Štěnovice, Akátová 435 (zem ×1,5) | 250 m / 180 | 419 300 tr., 21,0 MB | 790 326 tr., 7,6 MB | 11,2 s | tráva 84 %, zpevněno 16 % |
| Útušice | 250 m / 180 | 337 242 tr., 16,9 MB (kolo 2: 323 tis., 16 MB) | 756 026 tr., 7,5 MB | 8,5 s | pole 49 % |
| Plzeň, střed | 600 m / 250 | 917 838 tr., 45,9 MB | 2 187 498 tr., 22,0 MB | 26,6 s | katedrála 102,3 m, tmavá střecha, kámen |
| Plzeň, střed | 1 000 m / 250 | 997 076 tr., 49,9 MB (kolo 2: 985 tis., 49 MB) | 2 486 754 tr., 25,8 MB | 33,9 s | 777 střech |
| Pec pod Sněžkou (hory) | 500 m / 250 | 923 684 tr., 46,2 MB | 1 764 212 tr., 17,5 MB | 17,9 s | výška 132 mm (svah), les ve stínu v pořádku |
| Praha Háje (sídliště) | 500 m / 250 | 742 834 tr., 37,1 MB | 1 694 868 tr., 17,2 MB | 13,8 s | 47 světlých a 11 tmavých plochých střech |
| Telč (náměstí, kostel) | 250 m / 180 | 524 700 tr., 26,2 MB | 1 180 260 tr., 11,4 MB | 13,6 s | 84 červených střech |
| Český Krumlov (řeka) | 500 m / 250 | 868 286 tr., 43,4 MB | 2 037 228 tr., 20,7 MB | 18,9 s | |
| Český Těšín (hranice) | 500 m / 250 | 680 372 tr., 34,0 MB | 1 418 900 tr., 13,9 MB | 14,6 s | 19 % okna bez měření, varování |
| Šumava, les | 250 m / 180 | 542 110 tr., 27,1 MB | 729 830 tr., 7,0 MB | 12,0 s | 1 dům |
| Hradec Králové, areál | 250 m / 180 | 411 108 tr., 20,6 MB | 846 820 tr., 8,0 MB | 10,1 s | ploché střechy |

Všechna tělesa uzavřená, 1 skořepina, 0 špatných hran. Listy „snímek | návrh“ a čísla:
`C:/tmp/map_tool/round3/final/*_sheet.jpg`, `numbers.txt`, `log.txt`.

**Co se rozbilo a je opravené:** okno přes státní hranici. Server ČÚZK tam místo „nic“ vrací nuly, 45 m a
1e32 až 3e38 m smíchané s posledními měřenými body; model měl 5,5 m na výšku a 4 skořepiny. Teď: poskytovatel říká
rozsah výšek, které v zemi mohou být (`height_range`, ČÚZK 90 až 1 900 m), vše mimo je „bez měření“ i se 3 body
okolo, doplní se výškou nejbližšího měřeného bodu (žádný útes), nic tam nestojí, zem je tráva; stejně tak tam, kde
je snímek prázdný (bílý kus u okraje okna). Okno se staví, když má měření aspoň 40 %; jinak `no_measurements`.
Mapa dostane varování `partly_outside` (věta na stránce cs/en/es) a `notes.no_data`.

**Poskytovatel dat** (`App\Domain\Tools\MapProvider`, registr `MapProviders`, `config maps.providers`): stroj,
`MapBuilder`, `MapVillage`, stránka i API znají jen rozhraní; ČÚZK (`MapCuzk`) je první a jediný poskytovatel.
První poskytovatel v seznamu, který bod pokrývá, ho obslouží; když žádný, staví se z OpenStreetMap jako dosud.
Co musí nový poskytovatel dodat (podrobně v hlavičce `MapProvider.php`):

- **povrch a terén**: výšky s domy a stromy a výšky holé země, float32 TIFF, stejná mřížka, krok `resolution()`
  (0,5 m dává tvary střech, hrubší než 1 m ne), sever nahoře, převzorkované na čtvercové okno ve Web Mercatoru;
  bez dat = NaN nebo hodnota mimo `height_range`;
- **letecký snímek** v pravých barvách na totéž okno, asi dvakrát jemnější než výšky, s listím;
- **půdorysy budov** jako GeoJSON polygony ve WGS 84 (`layers.ruian`; `buildings`, `sheds` smí být prázdné);
- **silnice a voda**: čáry podle tříd (`layers.roads` hlavní / ostatní / ulice / cesty), toky čáry, vodní plochy polygony;
- **využití půdy** (nepovinné): polygony `layers.land {field, grass, paved, built}`, snímek je opraví;
- **hledání adres** (smí vracet nic), **obec** (obrys + body budov pro „celou obec“; null = nenabízí se);
- **atribuci**, kterou licence žádá (jde do souborů a na stránku), `key()` pro mezipaměť a záznamy, `covers()`.

Poskytovatel sám převádí svůj souřadnicový systém do těch dvou, které stroj čte (Web Mercator pro okno a rastry,
WGS 84 pro obrysy), a drží si vlastní mezipaměť a tempo dotazů. Stroj dostává `px_m`, `provider`, `attribution`,
`height_range` v `params.json` a nic z ČÚZK už natvrdo nezná.

### Server potřebuje (před nasazením)

- Balíčky Pythonu beze změny (numpy, scipy, Pillow, trimesh, manifold3d 3.x, fontTools). Žádná migrace.
- Sestavit frontend (`npm run build`): změnil se `map.ts` a `farm.ts`.
- Přepínač `FARM_QUOTE_MAP_MINUTES` (výchozí 1,5) jen při ladění. `maps.providers` má výchozí ČÚZK.
- ČÚZK: na okno o 7 dotazů víc (vrstvy využití půdy 138, 139, 134, 135, 142, 123, 115); když vrstva neodpoví,
  mapa se postaví bez ní. Mezipaměť starých oken tyto vrstvy nemá a `px_m`/`height_range` taky ne: stroj má výchozí
  hodnoty, ale kdo chce barvy podle ZABAGED u už staženého místa, musí mezipaměť okna smazat.
- Časy fronty: `BuildMap` 900 s (od kola 4 je to 1 500 s, viz oddíl 13); nejdelší stavba tady 34 s bez stahování.
- Knihovna památek: `top_m` katedrály (viz výše); záznamy s CC BY-SA se přestanou pokládat.

### Testy

`MapMeasuredTest` (9): návrh v barvách místa (části v pořadí palety, podíly země, barva každé střechy, tělesa a
filamenty 3MF), okno přes okraj měření (třetina bez dat: varování, žádný útes, uzavřené těleso), poskytovatel za
rozhraním (registr, cizí poskytovatel v konfiguraci, co nese `sources`), licence (SA se přeskočí).
`MapVillageTest` (4): díly jako kusy rodiče, jedna cena, JEDNA zakázka (low, bez podpěr, bez zálohy), po startu
dvě dětské zakázky. `PreSliceQuoteTest`: × 1,5 a bez podpěr jen u měřené mapy.

### Co není ověřené a slabá místa

- **Tisk** (žádný se nedělal), **řez Orcou** s výplní 10 % bez podpěr z aplikace, **server**, celá cesta složené
  mapy na produkci (platba, schválení, dětské zakázky na skutečných strojích, balení). Prohlížeč lokálně neotevřen:
  stránka je ověřená jen testy (texty, klíče) a kompilací.
- Odhad × 1,5 je proti jedinému kontrolnímu řezu z kola 2 stále o 13 % kratší; u jiné tiskárny a u velkých map
  neověřeno. Násobek je odhad, ne změřená hodnota.
- **Návrh 3MF u velkých map má přes 2 miliony trojúhelníků** (Plzeň 600 m: 2,19 mil., 1 000 m: 2,49 mil.; kolo 2
  mělo 1,75 mil.), tedy nad hranicí, do které web čte barvy z nahraného 3MF. Jednobarevné těleso je pod 1 mil.
- 3MF: překryv ležících vrstev země s deskou řeší řezač (které těleso má přednost), to je předpoklad, neřezáno.
  Až 11 barev v jednom projektu žádná tiskárna farmy neunese: projekt je podklad, tiskne se jednobarevně.
- Barvy jsou odhad ze snímku: fotovoltaika a světlíky dávají „tmavou“ střechu, plechová červená může vyjít hnědá,
  zpevněný dvůr ve stínu vezme třídu okolí. U složené mapy se barva střechy přes řez dílů může lišit (rozhoduje se
  v každém dílu zvlášť); v obrázku celé mapy to vidět je, v tisku ne (jedna barva).
- Za hranicí, kam ještě sahají výšky i snímek, ale ne půdorysy (pruh Polska u Těšína), vyjdou domy jako stromy.
- „Složená mapa je v prohlížeči malá“: neřešeno, nezjišťoval jsem příčinu.
- Mapa z OpenStreetMap násobek ani výplň 10 % nedostala (rozhodnutí: jen měřená mapa; její tvary a ladění
  vzorce jsou jiné).

## 13. Kolo 4 (5. 12. 2026): opravy po ověření (tisknutelnost, odhad času, řez, stránka zakázky)

Ověření kola 3 (`C:\tmp\map_tool\verify\slices.txt`) našlo jednu zábranu (Plzeň s katedrálou řezač odmítl) a osm
slabších míst. Tady je, co se změnilo. Nic není nasazené, tisk se nedělal žádný.

### 1. Mapa je tisknutelná už ze stavby

- **Příčina potvrzena.** Stejná Plzeň 600 m / 250 mm bez památek se řeže (1 016 min, 308,8 g). S památkami Orca hlásí
  „empty layer between 50.2 and 53“: špička věže katedrály je od 50,1 mm užší než 0,45 mm, nad ní je v 52,9 mm širší
  makovice. Vrstvy mezi nimi jsou prázdné a nad nimi ještě něco je, to Orca odmítne. Domy a stromy se jen zužují
  nahoru, tam chyba vzniknout nemůže (příliš tenký vršek řezač tiše uřízne).
- **Památka se klade jako reliéf vlastních výšek** (`monument_relief` v `engines/python/map_measured.py`): z modelu se
  vezme výška v mřížce 0,1 mm, díry se zavřou, a co stojí volně a je užší než `MIN_W` 0,9 mm, se po vrstvách buď
  rozšíří na 0,9 mm (části vyšší než 1,5 mm: věže, sloupy), nebo seřízne naplocho (drobnosti). Reliéf nemá převisy
  ani volné části a je s terénem jedno těleso. Katedrála má asi 20 tis. trojúhelníků, sjednocení 2,4–3,4 s (dřív
  u první verze opravy 60–117 s). Poznámka `monuments[].mended {thickened, cut, cell_mm}` říká, co se upravilo.
- **Špičky stromů** jsou seříznuté na 0,85 mm (dřív končily bodem 0,1–0,3 mm). Vedlejší zisk: méně odskoků trysky
  (Štěnovice 75 tis. → 52 tis. retrakcí).
- **Kontrola ve stavbě** (`printable`): hotové těleso se nad zemí prochází po 0,1 mm. Vrstva „chybí“, když v ní není
  nic širšího než 0,45 mm (`PRINT_OPEN`) nebo 0,36 mm (`PRINT_THIN`) a výš něco takového je. Když chybí vrstva,
  nebo památka začíná ve vzduchu, stavba skončí chybou `not_printable`. `build_printable` to pak zkusí jednou znovu
  bez památek (stojí tam změřená střecha) a do poznámek dá `monuments_dropped`. Zákazník tedy mapu dostane vždy,
  zaplacená zakázka na řezu nespadne. Výsledek je v `notes.printable {empty, floating, min_wall_mm}`.
- **Totéž na hotový soubor:** `python map_measured.py check <mapa.stl> [z_od]` → `{ok, empty, floating, top}`. Na
  starém modelu Plzně hlásí `empty [[50.3, 52.8]]` (Orca: 50,2–53), na novém a na všech 11 vzorcích nic.
- **Důkaz farmou:** Plzeň 600 m / 250 mm s katedrálou a morovým sloupem prošla skutečnou cestou
  (`OrderService::create` → `PrepareFarmOrder`, soukromá sqlite, Orca 2.4.2, bez `--no-check`): stav `sliced`,
  989 min, 308,1 g, 267 vrstev, žádné varování, celá práce 124 s. Stejnou cestou prošly Štěnovice, Útušice,
  Pec pod Sněžkou a dva díly obce; dalších sedm míst je řezaných Orcou přímo (profily repozitáře), také bez chyby.

### 2. Odhad času před řezem

Plošný násobek × 1,5 byl o 14–41 % krátký a u Kobry 3 Max šel koeficient rodiny opačným směrem. Nově
`PreSliceQuote::mapMinutes` (`config farm.quote.map`):

    minuty = (1,23 · gramy + 1,22 · metry_obrysů) · rodina · kvalita · rezerva

- `metry_obrysů` = délka obrysů všech vrstev, počítá ji stavba (`notes.print {wall_m, islands, layers, side_mm}`),
  u dílu obce ji nese i díl (`pieces[].print`). Mapa je deska se stovkami malých zdí, čas dělá plast a obrysy.
- `rodina`: Kobra 3 Max 1,03 (stejná mapa trvá o 3 % déle než na S1, ne o 10 % kratší), Kobra X 1,13 (dva řezy),
  Core One 1,17 (**neměřeno**, převzato ze vzorce pro figurky). `kvalita`: fine 1,52, draft 0,89 (poměry figurek,
  **neměřeno** na mapách). `rezerva` 1,02 (env `FARM_QUOTE_MAP_MARGIN`).
- Mapa postavená dřív nemá `wall_m`: platí starý vzorec × (`map_minutes_factor` + 0,004 za každý mm desky nad 100),
  tedy 1,82 při 180 mm a 2,10 při 250 mm.
- Na 18 řezech (11 míst, dva díly obce, desky 180 a 250 mm) je chyba −5 až +9 % včetně rezervy.

Cestou farmy (nabídka před řezem proti řezu; S1 pro 180 mm, Kobra 3 Max pro 250 mm; výchozí sazby repozitáře):

| model | trojúhelníků | nabídka min / g / Kč | řez min / g / Kč | chyba času | chyba g | celá práce |
|---|---|---|---|---|---|---|
| Štěnovice 250 m / 180 mm | 399 354 | 407 / 156,5 / 590 | 419 / 164,9 / 620 | −2,9 % | −5,1 % | 27 s |
| Útušice 250 m / 180 mm | 313 172 | 425 / 163,9 / 620 | 423 / 172,3 / 630 | +0,5 % | −4,9 % | 29 s |
| Útušice obec, díl B2 250 mm | 635 668 | 1 131 / 446,0 / 1 600 | 1 070 / 458,9 / 1 570 | +5,7 % | −2,8 % | 88 s |
| Plzeň 600 m / 250 mm s památkami | 843 168 | 1 066 / 293,7 / 1 310 | 989 / 308,1 / 1 270 | +7,8 % | −4,7 % | 124 s |
| Pec pod Sněžkou 500 m / 250 mm | 905 880 | 1 364 / 548,2 / 1 930 | 1 348 / 556,0 / 1 930 | +1,2 % | −1,4 % | 77 s |
| Útušice obec, díl C2 250 mm | 497 916 | 1 053 / 438,0 / 1 530 | 965 / 449,3 / 1 480 | +9,1 % | −2,5 % | 75 s |

Díly obce vycházejí nadhodnocené víc než samostatné mapy (silná plná zem se tiskne rychle). Dva díly jsou málo na
vlastní koeficient, nechal jsem je ve společném vzorci.

### 3. Ztenčování a časové limity

- **Měřená mapa se obecně neztenčuje** (`PrepareFarmOrder`, `SliceCalculation`): její stavba ji už kreslí lehce,
  obecný ztenčovač na ní ztratil až 93 s a svůj výsledek pak odmítl. V časech zakázky je
  `decimate_skipped = measured_map`. Štěnovice: celá práce 138 s → 27 s.
- **Řezač má pro samostatnou mapu dlouhý limit** (`engines.orca.timeout_max`, 1 200 s; dřív 180 s). Plzeň se tady
  řeže 114 s, Pec 66 s, díl obce 68–80 s.
- **`BuildMap` má 1 500 s** (dřív 900). Změřeno: Útušice, 10 dílů po 250 mm, 196–205 s s daty v mezipaměti
  (poprvé se stahováním a při sdíleném procesoru 406–435 s); díl 12–27 s. Lehké kopie dílů pro obrázek celku se
  staví bez barevného projektu (`no_design`). 16 dílů = odhadem 330 s tady, se stahováním a na vytíženém serveru
  2–3× tolik. **Pracovník fronty `interactive` nesmí mít limit kratší než 1 500 s.**

### 4.–6. Stránka zakázky a texty

- **Pevnost a podpěry jsou u měřené mapy zamčené** i na serveru: `OrderService::reslice` vrátí `MapBuilder::PRINT`
  (výplň 10 %, bez podpěr), ať stránka pošle cokoli, a výplň z pokročilých čísel nepustí. Stránka místo voleb
  ukazuje větu proč (`farm.map_order.fixed_*`).
- **Texty složené mapy** říkají jedno: cena je konečná, po zaplacení zakázku do 1 pracovního dne potvrdíme, pak se
  tisknou díly, odesíláme v den dotisku posledního (`farm.map_order.*`, cs/en/es).
- **Česká čísla:** `MapBuilder::many()` bere tvar `.one` / `.few` / základní (1 díl, 2 díly, 5 dílů; 1 den, 2 dny),
  totéž v `map.ts` a `giant_progress.ts`.
- **Druh nalezeného místa** z Nominatimu jde přes `MapData::kindOf` na jedno ze slov `MapData::KINDS`; návštěvník
  nečte syrovou značku OpenStreetMap („pedestrian“ je ulice, neznámé je „místo“).

### 7. Barevný návrh 3MF pod 1,5 mil. trojúhelníků

`design_parts(level)`: části návrhu se staví znovu s hrubší spodní stranou a skrytými plochami, a dokud je součet
nad `DESIGN_MOST` 1 500 000, zjednoduší se každá část o stupeň víc (0,03 a 0,06 mm). Plzeň 600 m: 2,30 mil. →
0,71 mil.; všech 11 vzorků ≤ 1,43 mil. (Pec 1 427 758 bez zjednodušení). `colors_tool.py analyse` návrh Plzně
přečte za 3 s (698 364 trojúhelníků, 10 barev). `notes.design {triangles, bytes, parts, level}`.

### 8. Složená mapa je v prohlížeči malá

Opraven jen vlastní blok mapy na stránce nástroje. Společné rozložení (`tools/page.blade.php`, `tool_page.ts`,
mřížka stránky zakázky) se v této větvi neměnilo, předělává ho `feature/unified-layout`. Co tam je potřeba: na
stránce zakázky je `#farm-side` vysoký jako okno, `#farm-card` se nesmršťuje a `#farm-viewer-card` má jen
`min-h-[180px]` včetně řádku „Upravit tvar“, takže plátno má asi 79 px. Plátno potřebuje vlastní nejmenší výšku
(asi 280 px nebo 35vh) a karta ceny má rolovat. Totéž jeviště na stránce nástroje.

### 9. `POST /api/calc/plate` vracelo 500

Příčina: `plate_shadow` ve `farm_tool.py` počítal konvexní obal v čistém Pythonu nad asi 200 tis. body (7 s
v klidu, přes 30 s při zátěži = limit). `PlateLayout` sám trvá 0,00 s. Oprava dvojí: body uvnitř osmiúhelníku
z osmi krajních bodů se zahodí před obalem (7,3 → 2,5 s, výsledek shodný se scipy), a pro měřenou mapu se stín
neměří vůbec (`PlateController`: čtvercová deska = její krabice).

### Barva pro jeden díl bez pětibarevného tisku (jen výpočet, `C:\tmp\map_tool\roads\summary.txt`)

Štěnovice 250 m / 180 mm. Žádný tisk, ruční minuty jsou odhad.

| varianta | čas | gramy | tisků | kusů k vložení | ruční práce (odhad) |
|---|---|---|---|---|---|
| dnes, jedna barva | 437 min | 166,6 | 1 | 0 | 2 min |
| A: síť cest od desky, domy vkládané | 644 min | 207,5 | 7 | 57 | 35–45 min |
| A2: síť cest jako list 0,8 mm | 494 min | 176,8 | 7 | 57 | 35–45 min + lepidlo |
| B: terén dvoubarevně na Kobře X, domy vkládané | 552 min | 173,7 | 6 | 56 | 30–40 min; + asi 90 min výměn barvy (předpoklad 60 s na výměnu) |
| C: celý díl barevně, Core One INDX | 578 min | 172,9 | 1 | 0 | 2 min |

Doporučení: zkušební tisk nejdřív C (jeden tisk, nic se neskládá; lože 248 × 205 mm, tedy díl nejvýš asi 200 mm,
250 mm se nevejde), potom terén z B. A je nejhorší: síť cest je na tomto kopci stěna 14–22 mm vysoká a 2 mm
široká. Ruční práci dělají domy (54 kusů na díl), ne cesty. C je řezané PrusaSlicerem 2.9.7, ne cestou farmy
(Orca 2.4.2 na profilech INDX z repozitáře padá).

### Server potřebuje (před nasazením)

- Pracovník fronty pro `BuildMap` s limitem aspoň 1 500 s; `PrepareFarmOrder` 1 500 s už má.
- Paměť: řez mapy 250 mm bere 2,1–2,2 GB (měřeno v kole 3, znovu neměřeno). Dva takové řezy zároveň = 4,4 GB.
- Nové proměnné nejsou povinné: `FARM_QUOTE_MAP_MARGIN` (1,02).
- Python beze změny (manifold3d, numpy, scipy, Pillow).

### Testy

`MapMeasuredTest` (10): nový test památky s jehlou tenčí než tryska a makovicí (mapa je tisknutelná, `mended`,
`check` na hotovém souboru; `check` chybu pozná na ručně udělaném tělese). `MapFarmPathTest` (4, nový): mapa se
neztenčuje a řezač dostane dlouhý limit, kalkulace také, stín desky se neměří, `BuildMap` 1 500 s.
`PreSliceQuoteTest`: vzorec z gramů a obrysů proti třem řezům, rodiny, starý násobek podle desky.
`MapVillageTest`: díly nesou `print`. `MapOrderPageTest` (4, nový): zamčené volby, texty složené mapy.

### Co není ověřené

- **Tisk.** Žádný. Šířka 0,9 mm u rozšířených věží a seříznuté špičky stromů jsou ověřené jen řezem.
- **Orca 2.5.0** (produkce) – vše řezáno místní 2.4.2. **Server**, produkční sazby a nastavení.
- Koeficient rodiny **Core One** a poměry kvality fine / draft pro mapy (neměřeno). Kobra X jen ze dvou řezů.
- Špička paměti při řezu po změnách (neměřeno znovu).
- **Prohlížeč:** body 4, 5, 6 a 8 jsou ověřené testy a kompilací, stránku nikdo neotevřel. Tvary čísel v JS
  (`map.ts`, `giant_progress.ts`) nemají vlastní test.
- Vzhled reliéfu památky posoudil jen obrázek z výpočtu (`C:\tmp\map_tool\round4\monument_before_after.png`):
  je to 2,5D, podhledy a průhledy (oblouky, okna věží skrz) zanikají.
- Řez s podpěrami „auto“ se nezkoušel; u měřené mapy je teď vypnutý natvrdo.
- Stavba 16 dílů v jednom běhu neměřena (počítáno z 10 dílů).

## 14. Ověření sloučené větve v prohlížeči (5. 12. 2026, větev `verify-1205-map`)

Prošlo se `deploy-1205-map` (jednotné rozvržení nástrojů + mapa kola 1–4) ve třech oknech (1440 × 900, 1280 × 650,
telefon 390 × 844) na soukromé databázi; snímky jsou v `C:	mp\map_toolerify2\`.

- **Složené mapy jsou za vypínačem** `MAP_COMPOSITIONS` (`config('maps.compositions')`, výchozí vypnuto), dokud
  nebude cesta poptávka → nabídka. Vypnuto: volba „Rozsah“ na stránce není (jen jedno okno), texty stránky ani texty
  pod nástrojem o dílech nemluví (`MapVillage::text()`, `MapVillage::textsFor()`; položky s `'tiles' => true` vypadnou,
  `'window'` je přepíše) a `POST /api/tools/map` i `/preview` se složenou mapou a `…/tiles/quote`, `…/tiles/order`
  vrací 404. Kód i testy složených map zůstaly, testy si vypínač zapínají
  (`MapVillageTest::test_maps_of_tiles_are_not_offered_while_the_switch_is_off` hlídá vypnutý stav).
- **Opravy:** po „Zapisuji model…“ se už neukáže znovu „Čekám ve frontě…“ (teď „Hotovo, zpracovávám soubor…“);
  tečky skončí i u mapy otevřené přes `?from=` během stavby; po nezdaru prázdný prohlížeč neříká, že je model ve
  frontě; popis stránky do 160 znaků (SeoTest byl červený).
- **Výška prohlížeče:** při 1280 × 650 zbýval s modelem pruh 890 × 114 px, s rozbalenými podrobnostmi 61 px. Stránka
  mapy má vlastní řádek stylu (od lg `#tool-viewer-card` min. 300 px, `#tool-stage` se posouvá) a podrobnosti se
  samy rozbalí jen ve vysokém okně: teď 890 × 300 px, s podrobnostmi 258 px. Na zakázce `#farm-viewer-card`
  min. 240 px místo 180 (plátno 600 × 139 místo 79 px při 1280 × 650). Obecná oprava patří do společného rozvržení
  (`tools/page.blade.php`: `#tool-viewer-card` `lg:min-h-[300px]`, `#tool-stage` `lg:overflow-y-auto`).
- **Řez přes farmu** (Štěnovice 250 m / 180 mm, Kobra S1, Orca 2.4.2): odhad 407 min / 156,5 g / 590 Kč, řez
  425 min / 165,5 g / 620 Kč (−4,2 % času; kolo 4 mělo 419 min).
- **Neověřeno:** tisk, Orca 2.5, server, platba, potvrzení složené mapy obsluhou a její dílčí zakázky, pruh
  „Spočítat cenu“ (cena před řezem byla zapnutá), anglická a španělská stránka v prohlížeči.

## 15. Hledání místa: registr ČÚZK, odkaz z mapy, souřadnice (6. 12. 2026, větev `feature/map-place-search`)

Místo mapy z měření (typ „místo“) se hledá jen ve státním registru (RÚIAN) vlastní vyhledávací službou ČÚZK; druhé
pole čte souřadnice z vloženého odkazu nebo z textu. Obě cesty končí stejným objektem místa
`{name, kind, country, display, lat, lon}`, který stránka bere odjakživa (`choose()` v `map.ts`), takže náhled, stavba
i uložené parametry jsou beze změny. Město a krajina (z OpenStreetMap, po celém světě) hledají dál obecným hledáním
(`/api/tools/map/places`).

- **Služby ČÚZK** (`App\Domain\Tools\MapPlaceSearch`, ptá se jen server, prohlížeč nikdy):
  `https://ags.cuzk.cz/arcgis/rest/services/RUIAN/MapServer/exts/GeocodeSOE/suggest?text=…&maxSuggestions=24&f=json`
  (našeptávač: `text`, `magicKey`, `type`), `…/GeocodeSOE/find?text=…&magicKey=…&outSR=4326&maxLocations=1&f=json`
  (bod vybraného, WGS 84), `…/RUIAN/MapServer/12/query` (bod → obec, bez geometrie: je bod v Česku?). Popis
  rozhraní: `geoportal.cuzk.gov.cz/Dokumenty/Rozhrani_GeocodeSOE.pdf` a `Vyuziti_extenze_GeococeSOE_a_funkce_QUERY.pdf`.
  Zdarma, bez klíče a registrace, komerční užití dovoleno (Podmínky poskytování síťových služeb ČÚZK, data RÚIAN
  CC BY 4.0); číselný limit není, ale kdo služby přetěžuje, může být odříznut. Proto: odpovědi se drží (návrhy 1 den,
  vybrané místo a obec bodu 30 dní), dotazy sdílejí s měřeními jeden limit 4 za sekundu (`map:cuzk`), požadavek čeká
  nejdéle 8 s.
- **Nabízené vrstvy:** obec, část obce (jen když se nejmenuje stejně jako obec nad ní), ulice, adresní místo; nejvýš 8.
  Katastrální území, ZSJ a další vrstvy služba vrací také, stránka je vynechává.
- **API:** `POST /api/tools/map/suggest {q, whole?}` (90/min; `whole` = celé jméno, zkouší i tvary z
  `IntakePlace::tries`: „Prahy“ → „Praha“), `POST /api/tools/map/pick {key, text}` (30/min; 404 `place_gone`),
  `POST /api/tools/map/locate {text}` (30/min; 422 `short_link` / `link_without` / `no_coordinates` / `outside`).
  Služba neodpovídá → 503 `cuzk_search_down` s větou pro zákazníka, plný limit → 503 `busy`.
- **Odkaz a souřadnice** (`App\Domain\Tools\MapPlaceLink`, čistá funkce textu, nic se nestahuje): desetinné stupně,
  stupně a minuty, stupně-minuty-vteřiny, písmena N/S/E/W i česká S/J/V/Z; Google Maps (`!3d…!4d…` před `@…`, `q`,
  `ll`, `query`, `destination`, cesta `/place/lat,lon`), mapy.cz a mapy.com (`x` je délka, `y` šířka; `id=lon,lat`
  se `source=coor`; `q`), OpenStreetMap (`mlat/mlon` před `#map=z/lat/lon`), obecně `lat`+`lon|lng`, `ll`, `center`,
  `cp`. Zkrácené odkazy (maps.app.goo.gl, goo.gl, mapy.cz/s, osm.org/go, bit.ly…) se odmítnou s prosbou o celý
  odkaz nebo souřadnice. Dvě čísla bez písmen: šířka první; obráceně jen když jedině tak vyjde bod v Česku.
- **Mimo Česko:** bod mimo obdélník Česka se odmítne bez dotazu; uvnitř obdélníku rozhodne registr (bod v žádné
  obci = cizina, např. Drážďany). Když registr neodpoví, bod se pustí dál (výšky řeknou zbytek při stavbě).
- **Stránka:** návrhy pod polem při psaní (300 ms po poslední klávese, od 2 znaků, jen typ „místo“), šipka dolů
  přejde do seznamu; „Hledat“/Enter u typu „místo“ ukáže návrhy registru (jediný vezme hned), odkaz nebo souřadnice
  v hlavním poli se přečtou stejně jako ve druhém poli. Přání z úvodní stránky (`search(true)`), které registr nezná
  (město v cizině), jde dál do obecného hledání jako dřív.
- **Texty:** `lang/src/map_place_search.json` (cs/en/es). **Testy:** `tests/Unit/MapPlaceLinkTest.php` (87 vstupů),
  `tests/Feature/MapPlaceSearchTest.php` (11; ČÚZK přes `Http::fake`).
- **Ověřeno 6. 12. 2026 z PC:** živé odpovědi služby (`C:\tmp\map_search\cuzk_live_responses*.json`), průchod stránkou
  na místním serveru proti živé službě v šířce 1280 a 390 px (`C:\tmp\map_search\*.png`, `walk_log_*.json`).
  **Neověřeno:** server (odchozí spojení na `ags.cuzk.cz` tam už běží kvůli měřením), anglická a španělská stránka
  v prohlížeči, skutečný telefon, chování při výpadku ČÚZK naživo (jen v testech).

## 16. Podrobnosti polohopisu ZABAGED®: potoky, cesty, pěšiny, železnice, druhy pozemků výškou (6. 12. 2026, `feature/map-zabaged`)

Po vytištěném vzorku Štěnovic: potok nebyl vidět, silnice sotva, pěšiny a železnice chyběly. Příčina v kódu: čára
měla nejmenší šířku 0,75 mm (2,5 buňky sítě 0,3 mm), potok se po převodu na buňky trhal a pěšiny (vrstva 82) ani
železnice (75, 76) se ze ZABAGED vůbec nečetly. Vše je pořád jen z ČÚZK (CC BY 4.0), nic z OpenStreetMap.

### Co se čte navíc (`MapCuzk`, jen se zapnutým `maps.measured.detail`)

- vrstvy `path_82` (Pěšina), `rail_75` (Železniční trať), `rail_76` (Vlečka): `MapCuzk::DETAIL`; vrstva, která
  neodpoví, se vynechá (mapa kvůli ní nespadne);
- atributy (`MapCuzk::FIELDS`): `typcesty_k` u Cesty (026 udržovaná, 025 neudržovaná), `typtoku_k` u Vodního toku
  (004 podzemní), `typ_pudy_k` u Ovocného sadu a zahrady (ZA zahrada), `pocetkolej` u železnice. Vrstva s atributy se
  ukládá pod vlastním jménem `<vrstva>.a.json`, takže starší odpověď bez atributů se za ni nikdy nevezme;
- `layers.paths`, `layers.rail` {75, 76}, `layers.landuse` {field, meadow, orchard, garden} v `params.json`.
  O 3 dotazy na okno víc (82, 75, 76), stejná keš 30 dní, stejný limit `map:cuzk`.

### Co stroj staví (`map_measured.py`, `params.detail`)

`detail.lines` (výchozí zapnuto, `MAP_MEASURED_DETAIL`):

| druh | zdroj | šířka ve skutečnosti | nejméně na modelu | v tělese | v barevném projektu |
|---|---|---|---|---|---|
| silnice, dálnice | 79 | 7 m | 1,5 mm | koryto 0,4 mm | díl `roads` |
| silnice neevidovaná, ulice | 80, 84 | 5 a 5,5 m | 1,2 mm | koryto 0,4 mm | `roads` |
| cesta udržovaná | 83 (026) | 3,5 m | 1,2 mm | koryto 0,4 mm | `roads` |
| cesta neudržovaná, pěšina | 83 (025), 82 | 2,5 a 1,5 m | 0,9 mm | koryto 0,2 mm (jedna vrstva) | nový díl `paths` |
| železnice, vlečka | 75, 76 | 5 m + 4,5 m za druhou kolej; 4 m | 1,5 mm | násep +0,4 mm, čárkovaně po 1,8 mm | nový díl `rail` |
| vodní tok | 93 (bez 004) | 2,5 m | 1,2 mm | koryto 0,4 mm | `water` (vlastní těleso) |

Nejmenší šířky jsou `MIN_LINE` 1,2 mm (tři stopy trysky 0,4) a `MIN_PATH` 0,9 mm (dvě stopy), a nikdy méně než
4, resp. 3 buňky sítě (u desky 350 mm je buňka 0,52 mm, čára pak má nejméně 2,1 mm). Čára na nejmenší šířce se kreslí
o buňku širší, protože síť bere střed buňky. Potok se po převodu na buňky uzavírá (mezery o jednu buňku), zbytek
pěšiny podél silnice, podél které vede, se zahodí. Kde se dvě čáry kříží: železnice běží dál, silnice je most přes
vodu, pěšina lávka. Železnice je čárkovaná (mapová značka): kusy náspu 1,8 mm, mezi nimi stejně dlouhé mezery
zpevněné plochy, takže se od silnice pozná tvarem i tehdy, když s ní sdílí nástroj. Bez `detail.lines` staví stroj přesně jako kola 1–4 (Štěnovice 250 m / 200 mm: 473 094
trojúhelníků jako vzorek z 5. 12.).

`detail.land` (výchozí vypnuto, `MAP_LAND_STEP` = 0,2 nebo 0,4 mm): druhy pozemků se liší výškou, ne barvou.
Každý druh leží o `step × úroveň` nad obyčejnou zemí, vše v barvě země (pole pak není vlastní barva, ubude jeden
nástroj). Úrovně `maps.measured.land_levels` (pravidlo majitele z 10. 12. 2026): pole 0, louka (139), sad (135 mimo
zahrady) a zahrada 1, tedy jedna úroveň trávy; les zůstává rovný. Zahrada je zahrada ZABAGED (135, `ZA`) a k tomu
parcela katastru druhu „zahrada" (RÚIAN vrstva 5, `druhpozemkukod` 5, soubor `lots.a.json`, `layers.lots`): ZABAGED
zahrady u novějších domů nemá a ty by ležely stejně nízko jako pole za nimi. Zahradu od louky odliší plot
(`maps.measured.land_fence`, `MAP_LAND_FENCE`, výchozí 0,6 mm, 0 = bez plotu): hřeben v barvě země kolem každé
zahrady, u paty 0,8 mm a aspoň 3 buňky, přerušený u silnice, cesty a vody, mimo domy; kus kratší než tři šířky se
nekreslí. Parcely, které jsou jedna zahrada, se spojují (11. 12.): katastr vlastníka neříká, proto dům (budova od 16 m², i chata) patří parcele, na které z větší části stojí, parcela „zastavěná plocha a
nádvoří" (13) patří zahradě, se kterou má nejdelší hranici, a parcela zahrady bez domu připadne sousední zahradě
s nejdelší společnou hranicí, přednostně té, která dům má; plot pak stojí jen mezi spojenými celky (`notes.detail.land.fence.lots/joined`). Když katastr
neodpoví, plot jde po obrysu zahrad ZABAGED. Pole poznáme podle brázd (`maps.measured.land_furrow`,
`MAP_LAND_FURROW`, výchozí 0,2 mm, 0 = hladké pole): hřebínky po 1,8 mm, u paty 3 buňky, podél delší strany pole,
dvě buňky od jeho okraje. Dům pod stromy (11. 12.): kde je na snímku přes 60 % půdorysu zelená koruna, dům nebyl změřen (DMP je koruna) a
dostane prostou výšku 4 m (`roofs.under_trees`); kde je zelená jen část (přes 15 %), střecha se prokládá jen body
mimo korunu (`roofs.part_under_trees`). Kůlny a chatky, které nejsou v RÚIAN ani v ZABAGED (`maps.measured.sheds`, `MAP_MEASURED_SHEDS`, výchozí zapnuto,
`detail.sheds`, 11. 12.): co stojí 2,1 až 6 m nad zemí, není na snímku zelené, leží mimo známé domy (1 m) a silnice
(7 m pás), je kompaktní obdélník 6 až 80 m² nejvýš 3,5× delší než širší, má hladký vršek (rovina do 0,35 m) a neleží
v díře lesa, se postaví jako dům (`roofs.found`). Pro spojování parcel zahrad se takový nález jako dům nepočítá.
Může jím být i karavan nebo jiný předmět, který stál na místě při laserovém měření. Potrubí, mosty a lávky (`maps.measured.spans`, `MAP_MEASURED_SPANS`, výchozí zapnuto, `detail.spans`, 11. 12.):
nadzemní potrubí ZABAGED (vrstva 89, `layers.pipes`) je šedá čára v barvě zpevněné plochy, 0,6 mm nad zemí; most je
tam, kde ho kreslí ZABAGED (vrstva 73, `layers.bridges`), nebo kde silnice, cesta, kolej či potrubí kříží vodu. Co
vede přes vodu nebo po mostě, neleží na změřeném terénu (ten klesá k hladině), ale rovně od břehu k břehu (přímka
proložená výškami obou předmostí, nejvýš 12 mm nad terén). Lávka bez pěšiny se najde z měřených výšek: nad vodní
plochou aspoň 1 m nad hladinou, nezelená, rovný pás od 8 m, třikrát delší než širší, do 6 m šířky, hladký, od břehu
k břehu; kreslí se jako pěšina (`notes.lines.pipelines/bridges/footbridges_found`). Sad poznáme podle
změřených stromů. Úroveň dostane jen plocha široká aspoň 3 buňky a
velká aspoň 30 mm²; strom stojí na ní, dům, silnice, cesta, kolej a voda si nechávají zem, jak byla změřena (plocha
k nim klesne během jedné buňky), takže se jejich tvar nemění.

`detail.tools` (výchozí 0, `MAP_TOOLS`): díly barevného projektu sdílejí nástroje tiskárny. Pořadí slučování
`SHARE` (6. 12. 2026 přeskládáno, majitel: „budovy se nesmí spojovat s cestami, cesty musí mít samostatnou barvu,
zpevněné plochy a pěšiny také“): silnice, zpevněné plochy a cesty/pěšiny mají vždy vlastní filament (`OWN`), nikdy se
nespojují s ničím jiným než kolej → silnice. Ostatní se slučuje jen s vlastním druhem: pole → tráva, památka → světlá /
tmavá / pálená střecha, hnědá → pálená, světlá → tmavá střecha, tmavá → pálená, nakonec stromy → tráva. Díl, který už
sdílí cizí filament, se dál nestěhuje. Na 8 nástrojů: tráva (+ pole) | zpevněná | silnice + kolej | cesty | voda |
pálené + hnědé | tmavé + světlé střechy + památky | stromy. `notes.detail` nese šířky, úrovně a
nástroje.

### Otevřené mosty: kdo vede nahoře, průjezd pod mostovkou, pilíře a žebra (13. 12. 2026, `feature/map-open-spans`)

Roman po tisku mapy Plzně (`map-4974037-1336696-180-barvy`): „otevřený průjezd, bylo by to dobré i u mostů nad řekami,
ale někdy jsou oblouky dlouhé na přemostění a museli bychom dát jemné podpěry“. Do té doby byl most jen nad vodou nebo
na čáře ZABAGED 73, plný až na zem, a kde se dvě cesty křížily, vyhrála barva podle pořadí kolej > silnice > pěšina
(v Plzni tak kolej „přejela“ silniční most, pod kterým ve skutečnosti vede). Zadání: `docs/prompts/mapa-otevrene-mosty.md`.
Přepínač `maps.measured.open_spans` (`MAP_MEASURED_OPEN_SPANS`, výchozí zapnuto, `detail.open_spans`; potřebuje `spans`);
vypnuto = stavba bajt po bajtu stejná jako před touto větví (ověřeno na Plzni 500 m, STL i 3MF).

**Kdo vede nahoře** (`find_decks`): pod mostovkou leží holý terén (DMR) metry pod změřeným povrchem (DMP), a to pro
cestu na mostě i pro cestu pod ním. Rozliší je konec mostu: cesta, která vede nahoře, na most plynule najede (povrch před
mostem a na něm je stejný, terén se k němu zvedne: opěra), cesta pod mostem narazí na schod vysoký jako průjezd. Čáry
jednoho druhu se spojí konec na konec, vzorkují se po bodu rastru (medián 1,5 m) a úsek aspoň 2 m nad terénem
(`DECK_UP`), dlouhý aspoň 4 m (`DECK_LONG`), s hladkým vrškem (koruny stromů nad cestou ne) je mostovka, když se za
oběma konci do 12 m dojde na zem a povrch se tam liší nejvýš o 1,4 m + 8 cm na metr (`DECK_JOIN`). Úsek, který vybíhá
z výřezu, má takový konec jeden. Čára mostu ZABAGED 73 podél úseku (aspoň 60 % délky) rozhodne i tam, kde konec není
jasný. Mostovka je pak celá plocha, která na pás cesty navazuje ve stejné výšce (do 1 m, nejdál 12 m do strany, mimo
domy): široký most s chodníky je jedna mostovka, cesty na ní mají svou barvu, zbytek je zpevněná plocha. Výška mostovky
je změřený povrch podél osy (vyhlazený po 4 m, na koncích posazený na terén), zvětšený stejně jako terén.

**Průjezd**: mostovka je vlastní těleso nad terénem. Terén pod ní se už nezvedá a nese to, co tam vede (kolej, silnice,
řeka, tráva). Kde je mezi terénem a spodkem desky aspoň `DECK_CLEAR` 0,8 mm (4 vrstvy), je mostovka deska `DECK_SLAB`
0,8 mm (4 vrstvy: první se přemostí, tři jsou zdravé) a pod ní je díra skrz; jinde je plná až pod zem (opěry, nízký
most). Roh mezi otevřenou a plnou buňkou je plný, průjezd tedy končí strmým zkosením na jednu buňku. Otvor musí vést
až k boku mostovky a mít aspoň 2 mm², jinak se nedělá. Mostovka je rovná, silnice a pěšiny v ní leží v rovině (koryto
0,4 mm by vzalo půl desky), jen čárky koleje stojí 0,4 mm nad ní jako na zemi. Kde mostovka není aspoň 0,3 mm nad
terénem (nájezdy), žádná není a cesta leží na zemi jako jinde; mostovka pod 12 buněk nebo pod 0,6 mm také ne. Od domů
a památek drží mostovka jednu buňku, stromy jednu buňku od ní (dvě stěny v jednom místě farma čte jako otevřenou síť).
V barevném 3MF se každá barva mostovky sjednotí s dílem té barvy (jedno těleso), jména dílů se nemění.

**Dlouhá pole**: otvor delší než `SPAN_FREE` 10 mm (délka podél osy; profil farmy `max_bridge_length 10`) se podepře
tak, aby žádné pole nebylo delší. Skutečné pilíře v datech nejsou (DMP vidí mostovku shora, ZABAGED je nemá), proto:
kde pod mostem je suchá zem a žádná cesta (hledá se třetinu rozteče na obě strany), stojí **pilíř** 0,9 mm silný (dvě
čáry trysky), vrostlý půl desky do mostovky, a zůstává; nad vodou nebo nad cestou **žebro** 0,45 mm (jedna čára), které
končí 0,2 mm (jednu vrstvu) pod deskou a po tisku se odlomí. Žebro vyšší než 5,5 mm má 0,9 mm (jedna čára té výšky se
pod tryskou kývá). Obojí stojí napříč mostovkou, 0,5 mm v zemi, v barvě desky mapy (nejčastější druh země: je v každé
vrstvě, žádná výměna nástroje navíc). `notes.lines`: `decks`, `open_spans`, `span_supports` (žebra k odlomení),
`span_piers`; `notes.spans.decks[]`: poloha, co nese, `open`, `clear_mm`, `open_mm`, `fins`, `piers`, osa.

**Lávky nad silnicí a kolejí**: hledání z výšek (dosud jen nad vodní plochou) bere i rovný nezelený pás aspoň 4 m
(`FOOTBRIDGE_OVER`) nad silnicí nebo kolejí, 8 m a delší, do 6 m šířky, třikrát delší než širší, hladký, který cestu
kříží (oba konce mimo ni, nejvýš 70 % na ní: kamion ani vagon to není) a za oběma konci do 12 m dojde na zem. Kde na
zem plynule najede, je to mostovka jako každá jiná; kde končí schody, stojí na koncích na plných sloupcích a je rovná
ve změřené výšce (`footbridges_over_ways`). Lávka nad vodou je s otevřenými mosty také mostovka.

**Okraj desky a díly**: mostovka, která vybíhá z výřezu nebo se dotýká okraje desky, zůstává celá plná (blok až pod
zem). Díl složené mapy (`tile`, `MapVillage`) otevřené mosty nedělá vůbec a staví přesně jako dřív: dva sousedé by se
o mostovce na společné hraně mohli rozhodnout různě a boční stěna dílu by dostala otvor.

**Potrubí** (Roman 13. 12.: tenká bílá čára přes řeku na jeho výtisku je plynovod, ne lávka) zůstává plné jako dosud:
je 1,2 mm široké a 0,6 mm nad zemí, deska 0,8 × 1,2 mm přes desítky milimetrů by byla nit, která se zlomí při odlamování
žeber i v ruce, a shora vypadá stejně jako plná.

**Ověřeno** (lokálně, 13. 12.): Plzeň 49.74037, 13.36696, deska 180 mm. Okno 500 m (1 : 2 800): silniční most
přes kolejiště (ZABAGED 73, silnice + chodník) je mostovka 24 mm dlouhá, otvor 21,9 mm, světlost 2,9 mm, dva pilíře
mezi kolejemi, koleje vedou pod ní; trojúhelníků 623 548 → 630 888, 3MF 1 339 302 → 1 342 834, stavba 16,9 → 16,4 s.
Okno 1 km (1 : 5 600): 4 mostovky (i 300 m dlouhá estakáda), všechny otevřené, světlost 1,0 až 1,5 mm. Síť: jedno
uzavřené těleso, každý díl 3MF uzavřený (trimesh), sondy pod mostovkou našly volný otvor (medián 1,9 mm) a volnou
vodorovnou cestu ven. Umělý most přes řeku 24 m (test) má otvor 31,5 mm, pilíř na břehu a dvě žebra ve vodě. Kontrolní
řez Orca 2.5 (profil Core One INDX 0,2 mm, bez podpěr): spodek desky jde jako `Bridge`, nejdelší tah 8,5 mm s žebry
0,9 mm, 16,5 mm přes žebro 0,45 mm s mezerou (leží na něm jako na podpěře), žebro 0,45 mm se tiskne jednou čárou,
žádné podpěry. Obrázky před a po: `C:\Users\roman\Desktop\mapa-viadukty\`.

**Neověřeno**: nic se netisklo (přemostění 10 mm, odlomení žeber a stopa po nich na vodě nebo silnici, kývání vysokých
žeber). Lávka nad silnicí jen na umělých datech, v Plzni žádná není. Mostovka v zatáčce má osu podle hlavního směru
(výška i žebra se počítají podél přímky). Odhad času před řezem (`notes.print`) mostovky nepočítá.

### Žehlení silnic na mapě v barvách (13. 12. 2026, `feature/map-open-spans`)

Roman po tisku F26-000259: vršek silnic vyšel hrubý, „žehlení na silnicích ano“. Mapa v barvách (`map_colours`) se
řeže jako projekt 3MF po dílech (`PaintedColors::project` → `colors_tool.py repaint`); repaint nově umí
`part_settings` {jméno dílu: {klíč procesu: hodnota}} a zapíše je k dílu v `Metadata/model_settings.config`.
`MapColours::partSettings` dává pro mapu `roads` → `ironing_type = top` (všechny horní plochy dílu; tok 10 %, rozteč
0,15, rychlost 30 bere z profilu). Díl se v projektu jmenuje `roads` („Silnice“ je jen popisek na stránce); silnice
na mostovce jsou týž díl. Kolej (čárky 1,8 mm) a pěšiny (čára 0,9 mm) se nežehlí: není co hladit. Kolej sdílí se
silnicí nástroj, ale je to jiný díl, žehlení se jí netýká. Přepínač `maps.ironing_roads` (`MAP_IRON_ROADS`, výchozí
zapnuto); platí při řezu, tedy i pro už postavené mapy při novém řezu, mapu není třeba stavět znovu.

Ověřeno řezem Orca 2.5 CLI lokálně (profil Core One INDX 0,2 mm, 8 filamentů): nastavení dílu z 3MF CLI ctí, v G-code
je `;TYPE:Ironing` jen s nástrojem silnic, ostatní typy tahů beze změny. Plzeň 500 m / 180 mm: 9 h 25 min 35 s →
9 h 39 min 08 s (+13,5 min, +0,07 g, 19,3 m žehlicích tahů). Neověřeno: tisk; řez cestou farmy na serveru (stejný
slicer, ale neproběhl); zákazníkova volba žehlení celého tisku (`PrintSettings`) platí dál pro ostatní díly.

### Zjednodušení podle měřítka tisku: NÁVRH za přepínačem (13. 12. 2026, `feature/map-generalise`)

Roman po tisku venkovské mapy 500 m (pole s brázdami, ploty, stromy, domy, řeka: dobrá) a větších výřezů na téže desce:
„u mapy nad 500 m se detaily tisknou docela špatně celkově“, „chci vidět návrh zjednodušené mapy pro měřítka nad 500 m“.
Zadání `docs/prompts/mapa-zjednoduseni.md`. Je to návrh k posouzení, výchozí stav vypnuto, nic se neviděl vytištěné.

**Co rozhoduje.** Ne výřez, ale kolik metrů připadá na milimetr tisku (`MPM = výřez / strana mapy`): 1 km na desce
360 mm je zase jemný detail. Prahy plynou z trysky: nejužší věc, která se vytiskne jako ona sama, má `MIN_W` 0,9 mm
(dvě čáry trysky 0,4).

| úroveň | m na mm | na desce 180 mm | proč právě tady |
|---|---|---|---|
| podrobná (dnešek) | do 3,0 (`GEN_DETAILED`) | do 540 m | nejmenší věc podrobné mapy (kůlna 2,7 m, plot) má ještě 0,9 mm |
| střední | do 9,0 (`GEN_MEDIUM`) | do 1 620 m | rodinný dům 8 m má ještě 0,9 mm; pod tím dům není těleso |
| hrubá | nad 9,0 | nad 1 620 m | dům se netiskne sám, zástavba jsou bloky |

Na desce 250 mm je podrobná do 750 m, na 350 mm do 1 050 m. Díl složené mapy zůstává vždy podrobný (díly mají nejvýš
500 m a všechny díly musí rozhodnout stejně; okraj 40 m by na slučování nestačil).

**Co která úroveň dělá** (`map_measured.py`, tabulka `GEN`; délky v mm tisku, takže se s měřítkem přepočítají samy):

| | střední | hrubá |
|---|---|---|
| domy (`general_houses`) | blíž než 0,9 mm = jeden blok; blok pod 1 mm² pryč (kůlna, garáž o samotě); užší než 1,2 mm → obdélník 1,2 mm; barva střechy bloku podle většiny; nízké domy ×1,5 (do 12 m, nad 24 m nic); nejméně 0,8 mm nad zemí | mezera 1,2 mm; pryč pod 0,5 mm²; nízké domy ×2; střechy vyhlazené (0,6 mm) |
| kůlny hledané z výšek | nehledají se | nehledají se |
| stromy (`general_trees`) | les = jedna hladká plocha (pás aspoň 1,2 mm široký, aspoň 4 mm², okraj o stupeň níž); strom o samotě jen s korunou 1,5 mm a výškou 10 m, jako nízká kopule; žádné kužely | pás 1,5 mm, 6 mm², žádné jednotlivé stromy |
| silnice (`prune_ways`) | silnice 79 vždy; slepé větve ulic a ostatních silnic kratší než 8 mm tisku pryč (pahýl do dvora), udržované cesty 12 mm | slepé větve pod 20 mm, udržované cesty pod 40 mm |
| polní cesty, pěšiny | slepé větve pod 25 mm pryč, zbytek sítě kratší než 40 mm (pěšiny 60 mm) pryč | žádné |
| voda | potoky, které spolu drží a mají dohromady pod 15 mm, pryč (co teče do rybníka nebo z výřezu, zůstává); rybník pod 2 mm² pryč | 40 mm, 3 mm² |
| pozemky | ploty nejsou; stupeň pozemku až od 60 mm²; zpevněná plocha v barvě až od 4 mm²; brázdy zůstávají | 120 mm², 12 mm²; brázdy zůstávají |
| otevřené mosty | průjezd jen se světlostí aspoň 1,2 mm (6 vrstev) | průjezd jen od 0,8 mm (4 vrstvy), jinak plný, ale se správným pořadím nahoře/dole; potrubí se nekreslí |

Brázdy zůstávají na všech úrovních: jsou to šrafy v milimetrech tisku (značka pole), ne detail místa, tisknou se stejně
v každém měřítku a bez nich je pole od louky k nerozeznání (barva pole se při 8 nástrojích spojí se zemí jako první).
Terén se nepřevyšuje víc než dosud (volba ×1 / ×1,5 / ×2 na stránce). Domy přes silnici se nespojí: mezera není širší než
nejužší kreslená čára a co by zavření položilo na silnici, kolej nebo vodu, se vrací. Blok s věží se nevypouští, věž
drží změřený vrchol. Památky, kolej, pruh se jménem a hrany desky se nemění.

Přepínač `maps.measured.generalise` (`MAP_MEASURED_GENERALISE`, výchozí false) → `detail.generalise` (`MapBuilder::detail`);
úroveň si stroj určí sám, pro pokus ji lze vynutit jménem (`"medium"`, `"coarse"`). Co se stalo, říká `notes.generalise`
(úroveň, m na mm, domy → bloky, koruny → lesy, délky čar před a po). Vypnuto = soubor bajt po bajtu stejný jako na main
(ověřeno: venkov 1 km, STL, 3MF i obrázek shodné); zapnuto a měřítko do 3 m na mm také.

**Čísla** (lokálně, deska 180 mm, 8 nástrojů, pozemky po stupních 0,2 mm s ploty a brázdami, tedy to, s čím Roman tiskl; produkční `.env` jsem nečetl; řez Orca 2.5 CLI,
profil Core One INDX 0,2 mm):

| mapa | úroveň | domy → bloky | stromy → lesy + stromy | čáry silnic a cest, m | trojúhelníky STL | čas tisku | výměny nástroje |
|---|---|---|---|---|---|---|---|
| venkov s řekou 49.66855, 13.37060, 1 km | střední | 155 → 116 (5 pryč, 19 zvětšeno) | 4 685 → 56 + 40 | 6 273 → 5 998 | 570 158 → 552 036 | 6 h 50 min → 6 h 27 min | 317 → 308 |
| Plzeň 49.74037, 13.36696, 1 km | střední | 196 → 134 (15 pryč, 11 zvětšeno) | 8 507 → 94 + 123 | 19 072 → 18 750 | 682 058 → 653 896 | 10 h 04 min → 8 h 16 min | 266 → 249 |
| venkov s řekou, 2 km | hrubá | 302 → 113 (26 pryč, 76 zvětšeno) | 20 879 → 23 + 0 | 18 401 → 11 589 | 630 104 → 607 512 | 6 h 47 min → 6 h 09 min | 362 → 324 |
| Plzeň, 2 km | hrubá | 847 → 382 (46 pryč, 87 zvětšeno) | 28 990 → 26 + 0 | 75 963 → 68 312 | 756 250 → 695 280 | neřezáno | neřezáno |

„Domy“ jsou tělesa domů před slučováním (řadové domy jsou už dnes jedno těleso). Čas šetří hlavně město (bloky jedné
barvy, žádné stromky ve dvorech); na venkově jsou to jednotky procent, protože většinu času dělá deska a terén.

Obrázky dnes / zjednodušeně, barevné 3MF a český popis pro Romana: `Desktop\mapa-zjednoduseni\` (`NAVRH.md`).

Neověřeno a slabá místa: nic se netisklo; výřez 2 km stránka nenabízí (`OWN_SIDE` do 1 500 m), stavěno přímo strojem;
úroveň rozhodují dva pevné prahy, mapa těsně pod a nad prahem se liší skokem; obrys bloku se jen zavírá (vnější rohy
ostré, vnitřní oblé), nenarovnává se do pravých úhlů; barva bloku podle většiny přebarví i velký dům jiné barvy;
důležitost pěšiny data neříkají, rozhoduje jen délka; na složené mapě se nezjednodušuje vůbec; odhad času před řezem
(`PreSliceQuote`) se pro zjednodušenou mapu nepřeměřoval; texty stránky a Maty o zjednodušení nevědí (přepínač je vypnutý).

Test: `MapMeasuredTest::test_the_generalisation_is_a_switch_that_is_off_and_changes_nothing_at_a_fine_scale`.

**Mosty a viadukty na zjednodušené mapě** (13. 12. 2026, Roman: „na modelu Plzně 2 km zjednodušeně nejsou viadukty?“).
Rozpoznání mostovek (`find_decks`) běží na každé zjednodušené úrovni, takže kdo vede nahoře, se pozná vždy: i když se
průjezd neotevře, je mostovka plná v barvě horní cesty ve změřené výšce a spodní cesta u ní končí (silniční most nad
nádražím se nekreslí s kolejemi nahoře). Mostovka dlouhá aspoň `raise_long` (10 mm tisku na obou úrovních, tabulka `GEN`),
jejíž skutečná světlost je pod nejmenší otevíratelnou (0,8 mm, na střední úrovni 1,2 mm), se zvedne jako zvýšené nízké domy
(kartografické zveličení): nejméně tolik, aby pod prostředkem byl průjezd, nejvýš `RAISE_MOST` 1,6 mm, a zvednutí
doběhne hladce (S-křivka přes 8 mm tisku nebo 45 % délky) na nulu u obou konců, takže cesta na zem navazuje bez schodu.
Pak platí obvyklá pravidla (pilíře a žebra pod polem delším než 10 mm). Kratší mostovky, mostovky u okraje desky a díly
složené mapy zůstávají plné. Poznámky: u mostovky `raised_mm`, u mapy `lines.decks_raised` a `generalise.decks_raised`.
Vypnuté zjednodušení je výstup bajt po bajtu stejný jako dřív. Test
`test_a_coarse_map_keeps_the_deck_and_lifts_a_long_low_deck_so_that_its_passage_opens`.

### Přepínače (`config/maps.php`, `measured`)

`detail` (`MAP_MEASURED_DETAIL`, výchozí zapnuto), `land_step` (`MAP_LAND_STEP`, 0), `land_levels`, `tools`
(`MAP_TOOLS`, 0). `spans` (`MAP_MEASURED_SPANS`, zapnuto), `open_spans` (`MAP_MEASURED_OPEN_SPANS`, zapnuto; vypnutím se
mosty vrátí k plným), `generalise` (`MAP_MEASURED_GENERALISE`, vypnuto; návrh výše). Z příkazové řádky: `matplace:map-place … --plain --land=0.4 --levels=field:0,meadow:1 --tools=8`.
Stránka ani texty nástroje se neměnily, jen dva názvy dílů (`map.part.paths`, `map.part.rail`).

### Licence a uvedení zdroje (ověřeno na stránkách ČÚZK 6. 12. 2026)

ZABAGED® je od 1. 7. 2023 otevřená data pod CC BY 4.0, stejně jako DMR 5G, DMP, Ortofoto a RÚIAN; podmínky ČÚZK
výslovně dovolují „užívat komerčně i nekomerčně“ a „vytvářet vlastní produkty“. Povinnosti: uvést zdroj ve tvaru
„ČÚZK, [rok]“, zpřístupnit podmínky užití odkazem a u upraveného díla popsat úpravu. Dnešní text v souborech
(`© ČÚZK (…), CC BY 4.0`) rok ani popis úpravy nemá: viz „Co zbývá“.

### Čísla (lokálně, deska 200 mm, buňka 0,3 mm)

Jsou v `C:\tmp\map_zabaged\cisla_a_zdroje.txt` (díly, trojúhelníky, šířky měřené na dílech, nástroje, řez).

### Testy (`MapMeasuredTest`, bez sítě)

`test_the_detail_draws_streams_paths_and_railways_as_parts_a_nozzle_prints`,
`test_without_the_detail_the_map_is_built_as_before_and_nothing_more_is_asked`,
`test_the_kinds_of_land_can_be_told_apart_by_height_in_the_ground_s_colour`.

### Co není ověřené a co zbývá

- Nic se netisklo. Řez PrusaSlicerem 2.9.7 (profil Core One INDX 8T z PC, ne cesta farmy) ukázal potok i cesty ve
  vlastních nástrojích; Orca a farma neověřeny.
- Složená mapa z dílů (`MapVillage`): čáry se kreslí podle polohy, stupně pozemků ale zahazují malé plochy podle
  okna dílu, na švu mezi díly se tedy stupeň může lišit. Neměřeno.
- Uvedení zdroje: doplnit rok dat a „data upravena“ do souborů, na stránku a na štítek výrobku.
- Hranice obce, mosty a hráze (73, 22), značené turistické trasy (vrstva 150, KČT, v ZABAGED od roku 2025) a
  významné body se nečtou.
- Barva cest `#E6D9B4` je blízko barvě pole; kde je pole barevně, sdílejí cesty nástroj se zpevněnou plochou.

## 17. Nabídky obchodníků: model obce na místě, cena, e-mail, odpověď (6. 12. 2026, `feature/sales-offers`)

Obchodníci v terénu nabízejí starostům barevný 3D model obce z mapy z měření (sekce 10–16). Není to CRM: pošta,
kalendář a kontakty zůstávají v Google Workspace. Na matplace je jen to, co je potřeba na místě z telefonu nebo
tabletu: náhled modelu obce, cena hned, nabídka e-mailem, výsledek, další.

### Role a kde co je

- **Role `salesperson`** (`User::ROLE_SALES`, `user_roles.role` má 20 znaků, hodnota 11): admin ji zapne na
  `/admin/users/{id}` (stejný přepínač jako admin a designer). `User::canSell()` = salesperson nebo admin.
  Middleware `sales` (`EnsureSalesperson`): host → přihlášení, ostatní 403. Obchodník nemá roli admin, takže
  `/admin/*` ho pošle na účet (jako každého); v hlavičce a na účtu vidí odkaz „Nabídky“.
- **Obchodník:** `/nabidky` (seznam), `/nabidky/nova` (nová nabídka), `/nabidky/{id}` (rozpracovaná, nebo detail
  odeslané). Vidí jen své nabídky (cizí 403), admin všechny.
- **Admin:** `/admin/sales` (všechny nabídky, filtr obchodník / stav / od–do / jen k vyřízení, součty podle obchodníka,
  CSV `/admin/sales/export.csv` se stejným filtrem, tlačítko „Vyřízeno“), `/admin/sales/prices` (ceník). V horní
  liště adminu „Nabídky“ s počtem zájmů k vyřízení.
- **Příjemce:** `/nabidka/{token}` (48 znaků, `Str::random`), `noindex`; draft ani špatný token se neotevře (404).

### Nová nabídka (`resources/views/sales/form.blade.php`, `resources/js/calc/sales.ts`)

1. Obec: hledání v registru ČÚZK (`/api/tools/map/suggest|pick|locate`, sekce 15), co model ukáže: jeden čtverec,
   celá obec z dílů, obdélník sloupce × řady; kolik území ukáže díl (150–1000 m nebo vlastní 150–1 500 m, díl složené mapy 150–500 m); deska
   180/250/350 mm s cenou dílu; stromy, památky.
2. Náhled: letecký snímek hned (`/api/tools/map/preview`, u složené mapy mřížka dílů), 3D model tlačítkem „Postavit 3D
   model“ (`POST /api/tools/map`, fronta, průběh podle `map.stage`, prohlížeč obarvený jako na stránce nástroje).
   Mezitím jde vyplnit příjemce. Model postavený z jiného nastavení se k nabídce nepřipojí (stránka i server
   porovnávají bod, výřez, desku, mřížku, stromy a památky); nabídka odeslaná bez modelu si ho postaví sama
   (`MapBuilder::create`, vlastník = obchodník) a veřejná stránka ho ukáže, až bude hotový.
3. Cena hned: `POST /api/sales/price` (počítá server, tatáž čísla, se kterými nabídka odejde).
4. Příjemce: obec, kontaktní osoba, funkce, e-mail, telefon, osobní věta do e-mailu (příjemce ji čte), poznámka jen
   pro obchodníka (nikam se neposílá), další krok dne.
5. „Uložit rozpracované“ / „Odeslat nabídku“. Odeslaná nabídka si nechává model a cenu; měnit jde příjemce a poznámky.

Složené mapy (celá obec, obdélník) zůstávají veřejnosti vypnuté (`maps.compositions` / `MAP_COMPOSITIONS` se
neměnilo): `MapVillage::offeredTo($user)` pustí náhled a stavbu složené mapy jen obchodníkům a adminům; veřejná
stránka nástroje, cena a objednávka složené mapy (`tiles/quote`, `tiles/order`) dál poslouchají jen přepínač.
Obchodník a admin nemají denní limit map (`MapApiController::create`).

### Ceník (`App\Domain\Sales\SalesPrices`, nastavení farmy `sales_prices`, výchozí v `config/farm.php`)

Cena = díly × cena dílu podle desky − sleva podle počtu dílů + rámeček + štítek; celé koruny bez DPH, DPH navrch.
Sleva: řádek s nejvyšším „od kolika dílů“, kterého počet dosáhne. Rámeček a štítek jsou příplatky za celou
nabídku a jen cenové položky (model nemá pruh s názvem; štítek s názvem obce dotiskne farma zvlášť naším nástrojem,
majitel 6. 12. 2026). Památky jsou u obchodníka zapnuté jako výchozí (majitel 6. 12. 2026). **Výchozí čísla jsou PLACEHOLDER** (nikdo je neschválil; majitel 6. 12.: „ceny zatím nech“):
díl 180 mm 2 900 Kč, 250 mm 4 900 Kč, 350 mm 7 900 Kč; sleva od 4 dílů 5 %, od 9 dílů 10 %, od 16 dílů 15 %;
rámeček 1 200 Kč, štítek 600 Kč; DPH 21 %; platnost 30 dní; „do 4 týdnů od objednávky“; „Ceny jsou uvedeny bez DPH,
DPH 21 % se připočítává. Platba na fakturu.“ Dokud admin neuloží ceník se zaškrtnutým „Ceny jsou potvrzené“
(`confirmed`), nabídka nejde odeslat (náhled a cena ano, s upozorněním). Nabídka ukládá cenu, se kterou odešla
(`price` JSON s rozpisem a fakty, `price_net`, `price_gross`).

### E-mail a veřejná stránka

`SalesOfferMail` (markdown `mail.sales_offer`, jazyk nabídky, odpověď jde obchodníkovi): obrázek (barevný model shora
`original.stl.top.png`, když je postavený jeden čtverec; jinak letecký snímek uložený při odeslání do
`storage/app/private/sales_offers/{token}/aerial.jpg`; adresa `/nabidka/{token}/obrazek`), co model ukazuje, velikost
a díly, měřítko, tabulka ceny bez/s DPH, platnost, dodací lhůta, poznámka k DPH, jméno, e-mail a telefon obchodníka,
tlačítko na veřejnou stránku a řádek zdroje. Veřejná stránka: 3D model (`/nabidka/{token}/model.stl`, přes token,
uuid souboru se neukazuje) nebo obrázek, totéž co e-mail, „Máme zájem“ (zpráva, fakturační údaje: název, IČO, adresa,
kontakt; vše nepovinné) a „Zatím ne“ (důvod). Bez platby online, na fakturu. Zájem → stav `interested`, k vyřízení
v adminu, e-mail `SalesOfferAnswerMail` adminovi (`admin_email`) a obchodníkovi; zakázka farmy se nezakládá.
Odmítnutí → `declined`. Objednaná nabídka zůstane objednaná, ať příjemce klikne cokoli. Po platnosti stránka řekne,
že vypršela, a zájem přijme dál. Žádný slib lidského designéra ani „farmy v Praze“ (test to hlídá v e-mailu).

**Řádek zdroje** (`App\Support\CuzkCredit`, klíč `map.attribution.cuzk` s `:year`): „Zdroj dat: ČÚZK, {rok}
(ZABAGED®, DMR 5G, DMP, Ortofoto ČR, RÚIAN), licence CC BY 4.0, data upravena (3D model)“ s odkazem na podmínky
ČÚZK; stejně na stránce nástroje mapy, v nabídce, v e-mailu a na veřejné stránce. Soubory (3MF) mají dál
`MapCuzk::CREDIT` bez roku (viz Co zbývá).

### Stavy a seznam

`draft` rozpracováno, `sent` odesláno, `interested` zájem, `considering` rozmyslí si, `declined` odmítnuto,
`ordered` objednáno (sloupec 24 znaků, nejdelší hodnota 11). V seznamu obchodníka jedním klepnutím (jen u odeslané),
poznámka, „další krok dne“ (seznam řadí podle něj), „Poslat znovu“ (cena zůstává), „Kopírovat odkaz“, „Otevřít
nabídku“. Odpověď příjemce stav nastaví sama.

### Soubory

`database/migrations/2026_12_06_100000_create_sales_offers_table.php`, `app/Models/SalesOffer.php`,
`app/Domain/Sales/{SalesPrices,SalesOffers}.php`, `app/Http/Controllers/Sales/OfferController.php`,
`app/Http/Controllers/SalesOfferPageController.php`, `app/Http/Controllers/Admin/SalesAdminController.php`,
`app/Http/Middleware/EnsureSalesperson.php`, `app/Mail/{SalesOfferMail,SalesOfferAnswerMail}.php`,
`app/Support/CuzkCredit.php`, `resources/views/{sales/*,admin/sales/*,mail/sales_offer.blade.php}`,
`resources/js/calc/sales.ts`, texty `lang/src/sales_offers.json` (cs/en/es, `scripts/lang_add.py`).
Testy `tests/Feature/SalesOffersTest.php` (9).

## 18. Mapa z měření objednaná v barvách, jen na INDX (6. 12. 2026, `feature/map-side-free`)

Roman: „Pokračovat“ u přesné mapy vedlo vždy na jednobarevnou zakázku (`model.stl`), barevný projekt byl jen ke
stažení. Teď stránka u jednoho okna nabízí **„Objednat v barvách“** a pod modelem odkaz **„Nebo objednat v jedné
barvě“** (dosavadní cesta, čisté jednobarevné těleso mapy).

- `POST /api/tools/map/{uuid}/colours` (`MapApiController::colours`, za `file` a `ToolGate`) → `MapColours::for`:
  z `model.stl.design.3mf` udělá **soubor vlastní** (`origin = map_colours`, `origin_ref` = uuid mapy, v
  `tool_params` poznámky mapy `method/print/scale/detail`), jeden na mapu (`tool_params.colour_file` u mapy), a pošle
  ho běžným zpracováním (`ProcessModelFile` → `PaintedColors::read`). Dál jde **cestou namalovaného 3MF**
  (docs/AL.md §14): díl na barvu, nejbližší cívky, projekt řezaný na jedné podložce s přemapovanými extrudéry
  (`colors_tool.py repaint` přemapuje `extruder` v `model_settings.config`, ověřeno na Plzni 1 km).
- Barvy se u takového souboru neslučují (`mergeBelow` 0) a čtou se s limitem nástrojů INDX (`ColorLimit::toolChangers`,
  8); na produkci má projekt díky `MAP_TOOLS=8` nejvýš 8 dílů.
- **Jen tiskárna s výměnou nástrojů** (`ModelFile::toolChangerOnly`, `FarmPrinter::printsColoursOf`): nabídka barev
  na stránce zakázky (`availableColors`, `machines`, `second`), předvýběr (`preselect`), stroj zakázky
  (`OrderService::create`, `machineForColors`), platba (`OrderFlow`, `painted_one_plate`) i příprava
  (`PrepareFarmOrder::prepareOnePlate`, důvod `tool_changer`) berou jen INDX; Kobra X s ACE nikdy. Když INDX barvy
  nemá nebo neběží, zakázka skončí `painted_one_plate` / `tool_changer`, řekne proč a nabídne jednu barvu.
- Jednobarevně jde barevný soubor tisknout kdekoli (jako každý namalovaný 3MF); jeho STL je sjednocení těles
  projektu, čistší jednobarevná cesta je odkaz na stránce mapy (původní `model.stl`).
- Díly se na stránce zakázky jmenují podle mapy (`map.part.*` podle barvy `MapBuilder::DESIGN`).
- Trojúhelníky: čtení barev 3MF má strop 2 000 000 (`colors_tool.py MAX_TRIANGLES`), návrh mapy drží
  `DESIGN_MOST` 1 500 000. Změřeno (deska 180 mm, `MAP_TOOLS` 0): Plzeň 1 km 753 706, 1,5 km 791 644, Praha 2 km
  984 796; čtení barev 3 s, díly 44 s (1 km).
- Velikost: Core One má podložku zhruba 250 × 220 mm (v testech 248 × 205), mapa 180 mm se vejde; 250 mm a 350 mm ne (příprava skončí `fit`, nabídne
  jednu barvu).

Test `MapMeasuredTest::test_a_measured_map_continues_as_a_colour_order_on_the_tool_changer_only` (mapa z fixtury,
`MAP_TOOLS=8`, Kobra X i INDX se stejnými barvami: zakázka na INDX, nabídka jen INDX, jedna barva jde, bez INDX
`painted_one_plate`/`tool_changer` a nabídka jedné barvy). Neověřeno: skutečný řez Orcou na INDX z aplikace a tisk.

## 19. Posun výřezu před stavbou (6. 12. 2026, `feature/map-side-free`)

Roman: výřez šel posunout jen novými souřadnicemi nebo jiným místem. U jednoho okna přesné mapy (stránka nástroje i
nová nabídka obchodníka) teď jde **táhnout leteckým snímkem** (místo jde s prstem, střed na opačnou stranu; klepnutí
jako dřív přesune střed na to místo) a **šipkami Na sever / Na jih / Na východ / Na západ** o čtvrtinu strany. Pod
snímkem je nový střed („Střed: 49.67120, 13.39870“), hlavní tlačítko pak postaví model znovu pro nový střed (stejný
rozsah i deska); v nabídce se nový střed propíše do náhledu, ceny a stavby jako každá změna.

`POST /api/tools/map/move {lat, lon, north_m?, east_m?}` (`MapApiController::move`, 60/min; posun nejvýš ±5 km)
přepočítá střed stejně jako dřívější klepnutí (111 320 m na stupeň) a drží ho v Česku kontrolou souřadnic
(`MapPlaceSearch::country`): za hranicí 422 `outside` („Tam už je hranice Česka…“), výřez zůstane. Texty
`lang/src/map_move.json` (cs/en/es), testy `tests/Feature/MapMoveTest.php` (posun, návrat, hranice mimo rámec i za
ním podle registru, nesmysly, stránka ve třech jazycích). Prohlížečem neověřeno (táhnutí na telefonu).

## 20. Mapa v barvách: rovnou na zakázku, cena s výměnami nástrojů, vlastní cívky cest (6. 12. 2026, `fix/map-colour-order`)

První skutečná zakázka F26-000247 (id 666, INDX) ukázala tři věci.

1. **Cesta.** „Objednat v barvách“ vedlo na kalkulaci a teprve pak na barvy. Teď jde jako každý nástroj přes
   `Stage.leave`: barevný soubor se počká zpracovat (až 150 × 1,5 s) a rovnou vznikne zakázka s barvami mapy na
   nejbližších cívkách INDX; jinak (farma zavřená, limit) se otevře kalkulace s důvodem. Odkaz „v jedné barvě“ jde stejně.
2. **Cena.** Zaplaceno 453 Kč (453 min, 166 g), řez po platbě 630 min / 188 g. Dvě příčiny: barevný soubor jsou tělesa
   projektu přes sebe (jeho plocha je o půl větší než u tisknutého tělesa, hrubý odhad gramů z ní nesedí) a vzorec mapy
   nepočítal výměny nástrojů. Teď `PreSliceQuote` bere u souboru `map_colours` objem, plochu a obrysy **původní mapy**
   (`MapColours::sourceOf`) a k tomu za každou výměnu barvy ve vrstvě (`PaintedColors::changes`, jako kalkulace)
   `farm.quote.map.tool_change_min` = 0,32 min (`FARM_QUOTE_MAP_TOOL_CHANGE_MIN`), gramy výměn 0. Kalkulace u barevné
   mapy ukazuje tytéž dvě ceny jako stránka zakázky (`OrderService::quoteForFile`, v barvách na INDX), dřív počítala
   výměnu jako u ACE 2,2 min a ukazovala jiné číslo; `PaintedColors::extra` má pro takový soubor stejnou sazbu.

   Kalibrace (Orca 2.5 z PC, profily INDX, test `MapColourCalibrationTest` spouštěný jen s `ORCA25_LOCAL` a
   `MAP_COLOUR_DIR`; mapy postavené `matplace:map-place 49.66881 13.39437 <strana> --plate=180 --tools=8 --land=0.4`):

   | mapa | řez v barvách | řez v jedné barvě | odhad jedné barvy | výměny | min / výměna |
   |---|---|---|---|---|---|
   | 1 km / 180 | 400 min, 112 g | 278 min, 113 g | 289 min, 105 g | 381 | 0,29 |
   | 1,5 km / 180 | 419 min, 110 g | 277 min, 112 g | 266 min, 102 g | 469 | 0,33 |

   Nový odhad: 289 + 381 × 0,32 = 411 min (řez 400), 266 + 469 × 0,32 = 416 min (řez 419). Gramy barevného tisku
   se od jedné barvy skoro neliší (INDX otírá trysku, nečistí do věže). Zakázka 666 se lokálně zopakovat nedala (její
   `wall_m` 144 neodpovídá žádné straně, kterou jsem zkusil); u ní by odhad záležel na počtu jejích výměn.
3. **Cesty, zpevněné plochy a silnice nikdy na jedné cívce** (`MapColours::OWN`, `separate`): když nejbližší cívky
   dají dvěma z nich stejnou, pozdější díl (díly jdou od největšího) dostane další nejbližší cívku, kterou žádný díl
   nemá, jinak kterou nemá žádný z těch tří. Platí v předvýběru (`OrderController::preselect`) i při zapnutí dílů
   (`OrderService::nearestForParts`); stránka zakázky to řekne (`colors_over`: „… proto má Cesty a pěšiny další
   nejbližší cívku“). V zakázce 666 dostaly zpevněná plocha i cesty bílou a obě střechy červenou, zem duhovou:
   INDX měl jen 8 cívek a žádnou zelenou. Střechy pravidlo nemají (zadání jen pro silnice, plochy a cesty).

Test `MapMeasuredTest::test_roads_paved_and_paths_never_share_a_spool_and_the_price_counts_the_tool_changes`.

## 21. Věže z měření (6. 12. 2026, `fix/map-towers`)

6. 12. 2026 Roman: věže jsou dominanty, musí být vždy. (Plzeň, náměstí Republiky, soubor 2222: katedrála sv. Bartoloměje
vyšla plochá, model měl 20,8 mm; Staroměstské náměstí, soubor 2221: Staroměstská radnice a sv. Mikuláš bez věží.)

**Příčina.** Každá budova dostala proloženou střechu (plochá, sedlová, valbová) s okapem na 15. a hřebenem na
97. percentilu naměřených výšek půdorysu. Věž je pár procent půdorysu kostela, takže nad 97. percentilem byla prostě
uříznutá a hřeben lodi se k ní naopak zvedl.

**Jak to funguje teď** (`map_measured.py`, smyčka střech, konstanty `TOWER_*`):

1. Výšky věže = naměřený povrch DMP lehce vyčištěný (medián ~1,5 m, a kde je vyšší, otevření 2 × 2 body, aby
   špička dva body široká zůstala).
2. Jádro věže: body půdorysu nad „tělem“ domu (85. percentil jeho výšek) o víc než 5 m, souvislá plocha aspoň 6 m²
   a aspoň 2 m široká (otevření kruhem), vrchol aspoň 8 m nad tělem a 12 m nad zemí. Komín, vikýř, strojovna výtahu
   ani pruh podél obrysu (zeď vyššího souseda) tím neprojdou.
3. Koruna stromu nad střechou není věž: víc než polovina bodů zelená jako listí (G > R + 8 a G > B + 15; měděná
   střecha je stejně modrá jako zelená, takže zůstane), nebo okolí 2 m mimo všechny obrysy je z víc než 35 %
   vysoké jako polovina „věže“ (koruna pokračuje za obrys). Počty v `notes.towers_passed_over`.
4. Střecha domu se proloží **bez** věží a jejich paty (2 m kolem), pak věž = vše nad proloženou střechou o 2 m a víc,
   co se jádra dotýká, nejvýš 4 m od něj (věž až k patě na střeše, ne jen to nad lodí); tam platí naměřená výška.
5. Špička užší než `MIN_W` (0,9 mm) stojí v plné výšce 0,9 mm široká, malá (pod 1,5 mm) se ořízne rovně — stejné
   pravidlo jako u památek (`stand_thin`, vytaženo z `monument_relief`); mění se jen věž a její okolí do `MIN_W`.
6. Rohy mřížky věže berou nejvyšší bod v okruhu jedné buňky, aby úzkou špičku nepřeskočily (hlavně lehké díly složené
   mapy, 150 buněk na díl).

Věž patří ke svému domu: stejná barva střechy (`roof_*`, třída domu z fotky), v barevném 3MF, v obrázku shora i v
odhadu tisku (`notes.print`). Domy přes řez dvou dílů se staví bod po bodu jako dřív (věž tam už byla, bez zesílení
špičky, aby oba díly stavěly totéž). Věž, která stojí jako samostatný obrys RÚIAN (Dobřany), byla vidět už dřív
(valbová střecha z jejích výšek). Volně stojící vysoké věci mimo obrysy (stožár) se dál berou jako stromy.
`notes.towers`: vrchol nad zemí (m), tělo domu (m), plocha (m²), místo na desce (mm), co se stalo se špičkou.

**Měřeno lokálně** (stejné parametry jako soubory, bez památek, PC):

| místo | výška modelu | věže | trojúhelníky | vrstvy 0,2 mm (`print.layers`) | `wall_m` | stavba | paměť |
|---|---|---|---|---|---|---|---|
| Plzeň 500 m / 1 : 2 800 | 20,8 → 32,6 mm | katedrála 68,4 m (DMP max 71,3; skutečně 102,3 m), 3 menší | 652 672 → 652 688 | 88 → 148 | 294,7 → 296,4 | 17–19 s | 1,6 GB |
| Praha Staroměstské nám. 250 m / 1 : 1 400 | 37,6 → 46,2 mm | radnice 53,2 m, sv. Mikuláš 2 věže + kupole ~46 m | 560 056 → 560 054 | 172 → 216 | 337,4 → 340,4 | 16–17 s | 1,2 GB |
| Štěnovice 400 m, Útušice 250 m, Ořechovka 400 m, Bubeneč 400 m, Dobřany 400 m | beze změny | žádná falešná | stejné | stejné | stejné | | |

Týnský chrám v okně 2221 není: leží asi 180 m východně od středu, okno 250 m sahá 125 m.

**Cena a čas.** Odhad mapy (`PreSliceQuote::mapMinutes`: gramy + obrysy) se pohne o pár minut (Plzeň +1,7 m obrysů
≈ +2 min, objem +0,07 %). Skutečný řez přidá vrstvy jen s malou věží (Plzeň +60 vrstev): u nich rozhoduje minimální
čas vrstvy, odhad je to podhodnotí řádově o 5–10 min. Neověřeno řezem.

**Památky.** Katedrála (Q1124051) kandidátem byla, ale jediná fotka na Wikidatech (P18, „Plzeň Cathedral of Saint
Bartholomew-0146 crop.jpg“) je CC BY-SA 4.0 a share-alike se od kola 3 nebere (`MapMonuments::free`); křížek
Q66051873 měl fotku CC0. V Praze stejně: radnice CC BY-SA 3.0, sv. Mikuláš FAL. Model by šel jen z volné fotky
(CC0/CC BY, třeba jiná fotka z Commons vybraná ručně a vložená `matplace:map-place --keep=Q1124051 --stl=… --top=102.3`),
nic placeného se v této větvi nespouští. Měřená věž proto stojí všude i bez modelu, jen nižší o to, co DMP na štíhlé
špičce nezměří (katedrála 71 m místo 102 m).

Test `MapMeasuredTest::test_a_tower_stands_as_measured_and_a_crown_over_a_roof_is_no_tower` (fixtura Útušic: věž 3 × 3 m
25 m nad domem se špičkou, zelená koruna nad jiným domem; bez zelené barvy by z koruny byla druhá „věž“ — ověřeno).
Obrázky před/po: `C:\tmp\map_towers\*.png`.

## 22. Generátor památek bere dominanty (6. 12. 2026, `fix/map-towers`)

6. 12. 2026 Roman: generátor památek má brát dominanty, ne křížky. (Na serveru bylo v knihovně 7 modelů: Mariánský sloup
a šest křížků / kaple z fotek CC0, katedrála sv. Bartoloměje ani pražské věže žádný.)

**Proč.** `notable()` řadila kandidáty podle počtu článků na Wikipedii a brala jen fotku z Wikidat (P18); katedrála
(Q1124051), Staroměstská radnice (Q2332231), sv. Mikuláš (Q2595999) i Týn (Q1453427) tam mají jedinou fotku CC BY-SA
nebo FAL, kterou od kola 3 nebereme (`MapMonuments::free`). Zbyly křížky s fotkou CC0, 2 mm na desce.

**Jak to je teď** (`app/Domain/Tools/MapMonuments.php`):

1. **Pořadí:** hodnost podle toho, čím je (`RANK`: katedrála 5; kostel, hrad, radnice, věž, brána, synagoga 4;
   vodárna, maják, mlýn 3; historická budova, kaple, sloup 2; pomník 1; boží muka / křížek 0), Wikidata P31 ji může
   zvýšit (`RANK_CLASSES`: katedrála, bazilika, kostel, radnice, věž, zvonice, hrad, synagoga, klášter, brána), pak
   velikost na desce, pak počet článků. Overpass se ptá i na `amenity=townhall`.
2. **Nic pod 5 mm:** velikost na desce = největší z délky obrysu v OSM (nově bez stropu 25 m, `extent_m`), výšky
   z OSM a výšky z Wikidat (P2048), krát mm na metr mapy (`forWindow(…, $mmPerM)`: deska / strana; složená mapa
   deska dílu / strana dílu). Pod `maps.monuments.least_mm` (5, `MAP_MONUMENTS_LEAST_MM`) se nic negeneruje, zpráva
   říká `skipped: small`. Křížek 6 m je při 1 : 2 800 2,2 mm, při 1 : 1 400 4,3 mm.
3. **Další fotka** (`betterPhoto`, jen dominanta s hodností ≥ 2 a velikostí ≥ 5 mm, nejvýš `search_most` = 4 položky
   na mapu a jen dokud není fotek na `per_map` + 1; výsledek i neúspěch v cache 30 dní): obrázek článku na Wikipedii
   (cs, en, de, pl, `page_image_free`, vybrali ho lidé), fotky Commons, které položku zobrazují (`haswbstatement:P180`),
   a fotky její kategorie (P373). Jen volná licence, aspoň 900 px kratší strana, JPEG, ne interiér (P5775, slova
   `NOT_THE_BUILDING` v názvu i kategoriích: interiér, detail, oltář, varhany, okno, deska, pohled z, noc, pohlednice,
   kresba, model…), ne stará rytina (rok před 1900 v názvu). Body: velikost (do 12 Mpx), +2 obrázek článku,
   +0,8 kategorie položky, +0,6 jméno v názvu, −1,5 pohled na celé město. Z nejlepších osmi se vezme první, který má
   nahoře oblohu (`sky()`: náhled 320 px, horní osmina modrá nebo světle šedá aspoň z 60 %; interiér ani kus zdi ji
   nemají); série jednoho autora bez oblohy se přeskočí celá. Autor a licence jako dosud (`credits`), v meta.json
   navíc `photo_from` (wikipedia / commons). Placené volání žádné, jen veřejná API Wikidat, Wikipedie a Commons.
4. **Měřené věže** (§ 21) zůstávají všude, kde model není.

**Co by se vybralo** (lokálně 6. 12. 2026, skutečná API, nic negenerováno):

| položka | fotka | licence | odkud |
|---|---|---|---|
| katedrála sv. Bartoloměje Q1124051 | Groll11.jpg (Andreas Groll, 1856, celá katedrála) | Public domain | Commons, kategorie |
| Staroměstská radnice Q2332231 | Approaching the Old Town Square Prague. - panoramio.jpg (věž radnice, za ní Týn) | CC BY 3.0 | Commons |
| sv. Mikuláš Q2595999 | Church of St Nicholas Old Town Square 2 (2541406412).jpg | CC BY 2.0 | Commons |
| Týnský chrám Q1453427 | Church of Our Lady Before Tyn in Old Town Square Prague (34349652964).jpg | CC BY 2.0 | Commons |
| Nanebevzetí P. Marie, Plzeň Q12030349 | Plzen 043.jpg (ulice, kostel z části) | CC BY 3.0 | Commons |
| sv. Michael, Praha Q3508403 | Praha - panoramio - samsonet dodo.jpg (panorama střech, slabé) | CC BY 3.0 | Commons |

Plzeň 2222 (500 m / 180 mm, `per_map` 2): katedrála (23 mm) a Nanebevzetí P. Marie (20 mm); křížek Q66051873
(2,2 mm) `small`. Praha 2221 (250 m / 180 mm): sv. Mikuláš (31 mm) a Staroměstská radnice (věž 41 m podle OSM,
30 mm); třetí by byl sv. Michael, Mariánský sloup (6,9 mm) až potom. Týn v okně 2221 není (§ 21).

**Slabá místa:** výběr fotky je pravidlo, ne oko: u menších kostelů může vyhrát pohled ulicí nebo panorama (sv. Michael).
Model se dělá jednou a pak slouží všem mapám, takže před velkým generováním stojí za to fotky projít; špatný model jde
nahradit `matplace:map-place --keep=Q… --stl=…`. Modely křížků už v knihovně na serveru zůstávají (kladou se zdarma).

## 23. Památky v adminu: schválené automaticky, zamítnutí jedním tlačítkem (7. 12. 2026, `feature/monuments-admin`)

7. 12. 2026 Roman: „Generovat automaticky. V adminu nové památky mít jako schválené.“

- **Generování zůstává automatické** se stejnými stropy (`MAP_MONUMENTS_PER_MAP` 2, `MAP_MONUMENTS_PER_DAY` 6), žádné
  schvalování předem. Každý nový model dostane v `meta.json` `status: approved`, `made_at` a `made_for` (soubor mapy,
  uživatel nebo host, z kontextu `BuildMap`), vedle fotky, licence, autora a `photo_from` jako dosud (`MapMonuments::keep`).
- **Stránka** `/admin/farm/monuments` („Památky na mapách“ v řádku farmy vedle Poptávek soch,
  `App\Http\Controllers\Admin\MonumentsController`, `MapMonuments::library`): každá památka z knihovny
  (`storage/app/maps/monuments/<QID>`) s názvem, odkazem na Wikidata, fotkou (náhled z `photo.jpg`, jinak z Commons),
  obrázkem pro generátor (`concept.png`), odkazem na zdroj, licencí a autorem, datem, mapou a zakázkami, pro které
  vznikla, velikostí modelu (trojúhelníky, MB) a stavem **Schváleno / Zamítnuto**. Náhled 3D modelu není (vykreslení
  v Pythonu by u modelu z Tripa trvalo desítky sekund; fotka a obrázek pro generátor stačí).
- **„Zamítnout“** zapíše `status: rejected` (+ `status_at`, `status_by`) do `meta.json`. Zamítnutá památka se na žádnou
  mapu nepokládá a znovu se negeneruje ani bez modelu v knihovně (`forWindow`: `skipped: rejected`); na mapě zůstane
  naměřená budova s věží (§ 21). **„Vrátit“** ji schválí zpět a pokládá se z knihovny, nic se negeneruje.
- **Bez tabulky a bez migrace.** Starší modely (na serveru 7: Mariánský sloup a šest křížků / kaple) nemají pole
  `status`, takže se ukazují jako schválené; co jejich `meta.json` nemá (mapa, datum), stránka řekne „neznámo“ nebo
  vezme datum souboru. Zamítnout jde i model bez `meta.json` (soubor se pak založí).
- Testy `tests/Feature/MonumentsAdminTest.php` (nová památka schválená s údaji, zamítnutá se nepokládá a negeneruje,
  „Vrátit“, staré modely jako schválené, stránka jen pro admina), generátor nahrazen testovacím výrobcem.

## 24. Díly podle měřítka, všechny domy, výběr dílů klikáním: jen admin (26. 12. 2026, `feature/map-scale-tiles`)

Roman: „oprav a uprav nástroj na tisk dlaždic alespoň pro mě, tady je jen 9 dílů“. Dosud díl ukázal 150, 250 nebo 500 m, díl
s méně než 5 domy vypadl a mapa měla nejvýš 16 dílů, takže Útušice 1 : 500 složit nešly.

- **Měřítko** (`scale` = `side` | číslo 300 až 3000 po stovkách, `MapVillage::scale`; na stránce 500, 1000, 1500, 2000 a „Vlastní“;
  obdélník má pro admina až 9 × 9 dílů): díl ukáže deska × měřítko (`MapVillage::tileMetres`; 180 mm při 1 : 500 = 90 m).
  Stránka při volbě měřítka přepne terén na 1× (při 1,5× by kopec Útušic měl přes 10 cm).
- **Které díly** (`edge` = `dense` | `all`): `all` = každý díl, na kterém stojí dům. Útušice, deska 180 mm: 1 : 500 **72 dílů**
  (15 × 12, 2,7 × 2,16 m), 1 : 1000 **26 dílů** (7 × 6), v obou všech 310 domů.
- **Výběr** (`pick` = názvy dílů): klik do snímku díl vynechá nebo přidá (i prázdné pole), „Začít od nuly“, „Vrátit výběr“, snímek
  jde zvětšit na celé okno. Mřížka a názvy se výběrem nemění.
- **Společná nula** se čte z terénu CELÉ mřížky (`MapVillage::zero`, `MapProvider::groundOfBox`, bod po metru, o 0,25 m níž),
  ne z vybraných dílů: obec stavěná po částech má všude stejnou nulu. Nízké místo na kraji mřížky tím díly o něco zvedne
  (Útušice 1,5 m = 3 mm při 1 : 500).
- **Strop**: admin 90 dílů (`MAX_TILES_ADMIN`), ostatní dál 16. Nad 16 dílů je obrázek celé mapy hrubší (75 buněk na díl).
- **Stavba po částech**: po `maps.chunk_seconds` (420 s) úloha `BuildMap` uloží hotové díly do `tiles/*.json` a zařadí se znovu na
  konec fronty (`MapUnfinished`); jinak by obec narazila na limit 1 500 s a blokovala ostatní.
- **Jeden díl v barvách**: u hotové mapy tlačítko na každý díl, jde cestou `MapColours` (zakázka na INDX).
- **Všechny díly v barvách** (Roman: „tisknout se bude jen na Prusovi s 8 barvami, jinde ne“): adminovi hlavní tlačítko mapy z dílů
  založí zakázku na každý díl (`MapTileOrders`, `POST /api/tools/map/{uuid}/tiles/colours`), jen na INDX. Jedna barva návrhu je
  u všech dílů tatáž cívka; když se jeden díl zaplatí, čekající díly převezmou jeho cívky (`OrderFlow::pay`). Díly se platí zvlášť.
  Když INDX není na příjmu, zakázka nevznikne (`no_tool_changer`), jinak by šla jednobarevně na jiný stroj.
- Příkaz: `matplace:map-place 49.677629 13.391144 90 --village --all --scale=500 --pick=G6,H6 --plate=180 --ground=1`.

Neověřeno: tisk; stavba všech 72 dílů najednou (ověřeny dvojice dílů); objednávka 72 dílů jako jedné zakázky.
