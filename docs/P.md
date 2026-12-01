# P: tvar z obrázku a jména (session 1, vánoční sada)

Větev `feature/tools-shapes` (z `main` 4438a2d, 7. 10. 2026), zadání `docs/prompts/nastroje.md`, část „Session 1“.
Tenhle dokument popisuje **první várku**: obrázek v barvách filamentů a deset nástrojů, které na něm stojí – celou vánoční sadu ze zadání. Zbytek session 1
je v sekci 7 jako to, co teprve přijde.

## 1. Co vzniklo

**Deset nástrojů v katalogu**, každý s vlastní stránkou, kartou, SEO texty ve třech jazycích a třemi ukázkami:

| nástroj | adresa | kind | co přidává k obrázku |
|---|---|---|---|
| Vánoční ozdoba z obrázku | `/tools/ornament` | `ornament` | očko na stužku; tvar podle obrázku, kruh nebo hvězda |
| Přívěsek z obrázku nebo jména | `/tools/charm` | `charm` | očko kdekoli na obrysu; tvar podle obrázku, kruh, obdélník |
| Klíčenka se jménem nebo obrázkem | `/tools/keychain` | `keychain` | otevírá se se jménem na zaobleném obdélníku, očko vlevo, otvor 3–8 mm |
| Náušnice z obrázku | `/tools/earrings` | `earrings` | pár stejných nebo zrcadlových, obě na jedné podložce |
| Magnetka z obrázku | `/tools/magnet` | `magnet` | kapsa na magnet vzadu (lepení, nalisování, skrz, bez), předvolby disků |
| Podtácek s obrázkem | `/tools/coaster` | `coaster` | kruh, čtverec, šestiúhelník; drážky zespodu |
| Perníček se jménem | `/tools/gingerbread` | `gingerbread` | tvar je náš (panáček, srdce, hvězda, stromek), poleva vlnkou nebo linkou, jméno se samo vejde |
| Sušenka s polevou | `/tools/cookie` | `cookie` | tvar ze siluety nebo obrázku, zaoblená hrana, **poleva kreslená myší v náhledu** |
| Zápich do dortu se jménem | `/tools/cake-topper` | `topper` | číslo, srdce, hvězda, kruh nebo jen nápis; jméno přes tvar druhou barvou; 1–2 hroty 30–100 mm |
| Velké písmeno se jménem | `/tools/name-letter` | `name_letter` | první písmeno jména 60–200 mm vysoké a 3–15 mm silné, celé jméno na něm druhou barvou |

**Obrázek v barvách** (`engines/python/shape2d.py`, funkce `colors`) – sdílené pro všechno, co přijde (sušenka,
filament‑art v session 3):

1. PNG / JPG / WebP / SVG (barevné SVG se nakreslí jako obrázek, výplně v pořadí kreslení) → mřížka nejvýš 560 buněk
   na delší straně; kontrast, jas a sytost fotky.
2. **Pozadí pryč**: průhlednost, když ji obrázek má; jinak barva, která se dotýká okrajů (medián okraje, tolerance
   ΔE 3–38 podle posuvníku „síla“, výchozí 30 = ΔE 13,5) a jen to, co je s okrajem spojené. Jde vypnout – pak je
   motivem celá fotka.
3. **Barvy**: k‑means v Lab s pevným začátkem (stejný obrázek = stejné barvy), 1–8 barev; středy bližší než ΔE 7 jsou
   jedna barva; skvrny pod 1 mm² a čáry užší než tři buňky (lem každé vyhlazené hrany) připadnou sousedovi; barva
   pod 0,3 % plochy zaniká. Barvy jsou očíslované podle plochy (1 = největší) – to číslo je vidět na stránce a nese
   ho díl `color_<n>`.
4. **Filament ke každé barvě**: nejbližší cívka v Lab z těch, které jsou skladem, mají obyčejnou barvu (ne duhové
   a svítící) a jsou z plastu, kterého je skladem nejvíc (`ParametricGenerator::spools()`); každá barva jinou cívku,
   dokud to dává smysl. Návštěvník může kterékoli barvě dát jakoukoli cívku z okna Barva, barvy přeskládat (co leží
   na čem) a dvě sloučit.
5. **Obrysy**: maska se rozmaže (σ = 0,7 buňky + vyhlazení v mm) a obrys je tam, kde přechází přes polovinu
   (`skimage.measure.find_contours`) – hrany jsou hladké, ne schodovité, a maska uvnitř jiné masky dá obrys uvnitř
   jejího obrysu. Každá barva má dvě plochy: `own` (jen ona) a `stack` (ona a všechno nad ní).

**Builder** `engines/python/shape_kinds.py` – jeden pro všech deset produktů. Díly: `body` (podklad s očkem),
`color_<n>`, `rim`. Dva způsoby, jak barvy vytisknout:

- **nad sebou (výchozí)**: každá barva je o krok výš než ta pod ní (0,4–1,2 mm po 0,2; náušnice a podtácek
  0,2–0,8). V každé vrstvě tisku je jediný filament, takže to vytiskne **každá tiskárna výměnou filamentu ve výšce**.
  `notes.color_changes` říká, kde (`z`, díl, kód cívky, hex).
- **zarovno** (`flush`) a **lem ve vlastní barvě** (`rim`): barvy sdílejí vrstvu → `notes.multi_material`. Stránka
  to řekne dřív, než člověk klikne dál.

Podklad má barvu nejnižší barvy obrázku (žádná výměna navíc: obrázek ve dvou barvách = jedna výměna, to, co farma
umí už dnes). U kruhu, čtverce, šestiúhelníku, hvězdy a obdélníku s vyříznutým motivem dostane podklad cívku, která je
od všech barev motivu nejdál (sněhulák s černým kloboukem skončí na fialové, ne na černé ani na bílé).

**Perníček se jménem** je totéž naruby: tvar kreslíme my (`_gingerbread`: panáček s obličejem, knoflíky a polevou na
nohách; srdce a hvězda s polevou po obvodu; stromek se dvěma girlandami), návštěvník přinese jméno. Jméno se zmenší tak,
aby se vešlo do nejširšího místa tvaru; pod 3 mm výšky písmen přijde upozornění. Těsto dostane cívku nejbližší perníkové
hnědé, poleva nejsvětlejší – dvě barvy nad sebou, jedna výměna. Srdce visí za zářez mezi laloky, ne za jeden z nich.
Zadání ho chtělo jako tvar cedulky (`sign`); je v rodině `shape`, protože z ní má barvy, očko tažením i projekt s výměnou.

**Sušenka s polevou** (`cookie`): těsto je silueta z knihovny, vlastní obrázek nebo nápis; horní hrana je zaoblená
o 1,5 mm po vrstvách (`_rounded_top`). Jednobarevná silueta je jen tvar, z barevného obrázku se stane poleva (barva,
která je stejně těsto, se vynechá). **Polevu kreslí návštěvník v náhledu**: tlačítko „Kreslit polevu“ otočí pohled
shora a tah myší nebo prstem je tah sáčku (`viewer.ts` `setDraw`; během tahu je vidět čára, po puštění přijde skutečný
model). Barva z okna Barva, šířka 1,5–4 mm, hrot kulatý / plochý / tečky, klepnutí = tečka; „odebrat poslední tah“,
„smazat polevu“, zpět/vpřed. Tahy se ukládají v podílech šířky obrázku (`strokes`, nejvýš 60 tahů po 48 bodech),
takže na větší sušence leží tam, kde byly. V Pythonu je tah stuha podél bodů (`_stroke`); tahy jedné cívky jsou díl
`icing_<n>` a vrstva jako každá jiná barva: později použitá cívka leží výš a pod ní se nižší vrstvy doplní, takže
i ručně zdobená sušenka má v každé vrstvě tisku jediný filament. Poleva se drží 1,8 mm od zaoblené hrany.
Dlouhá kresba se nástroji předává souborem (`@cesta`), ne příkazovou řádkou. **Každý tah jde posunout a smazat**
ze seznamu tahů pod perem (šipky po 2 % šířky obrázku, křížek); zadání chtělo výběr klepnutím na tah v náhledu
a tažení – seznam dělá totéž bez zásahu do vieweru. Zkoušeno v prohlížeči na uloženém návrhu se třemi tahy.
**Cukrovinky** jsou dva další hroty kreslení, ne motivy z knihovny:
„Bonbony“ (kulatý bonbon skoro třikrát širší než čára, klepnutím jeden, tahem řada) a „Sypání“ (tyčinky
rozházené podél tahu, pro stejný tah vždy stejně). **Tácek na vystavení** je volba: mělký tácek ve tvaru sušenky se
vytiskne vedle ní, v jejím dílu a nižší, než je sušenka silná, takže se ho výměny filamentu pro polevu netýkají.
**40 polotovarů**
(20 vánočních, 20 halloweenských) přibylo 8. 10. jako kategorie „Sušenky“ knihovny obrázků
(`engines/artwork/cookies/`, vlastní kresby z `_draw.py` tamtéž): okno s obrázky se u sušenky otevírá rovnou na ní
a polotovary může použít i každý jiný nástroj s obrázkem. Zadání je chtělo v `engines/shapes/cookies/`; knihovna
je jediné místo, kde se obrázky vybírají, hledají a mají jména ve třech jazycích, tak jsou tam.

**Zápich do dortu** (`_topper`): tvar (číslo tučným písmem, srdce, hvězda, kruh, nebo nic) a přes něj jméno; šířka
jména je v % šířky tvaru (smí přesahovat), poloha v % jeho výšky. Pod jménem leží jeho rozšířená kopie v barvě tvaru,
takže drží i písmena mimo tvar; co by přesto odpadlo, sváže můstek (`S.joined`). Hroty jsou ploché, 4 mm široké, se
špičkou; nástroj je posadí tam, kde nad nimi tvar opravdu je (mezeru ve jméně nebo zářez srdce obejde ke středu).
Všechno je jeden kus + jméno o krok výš druhou barvou. Stránka i FAQ říkají, že tištěný plast se nemá dotýkat jídla
(hroty do fólie nebo do brčka). **Tohle není skladba vrstev ze zadání**: žádný seznam vrstev ani gizmo ve vieweru,
rozvržení je pevné a mění se třemi posuvníky. Volná skladba (`compose`: šablona + texty + motivy, posun, otočení,
zvětšení v náhledu) zůstává otevřená; cedulka a klíčenka, které na ní zadání také staví, mají zatím své formuláře.

**Velké písmeno se jménem** (`_name_letter`): tučné písmeno (bezpatkové, patkové nebo strojové) a na něm jméno tam,
kde má písmeno nejvíc místa – `_room` hledá největší obdélník v poměru stran jména, naležato i otočený o čtvrt kruhu
(podél svislého tahu), 1,5 mm od okraje. Pod 4 mm výšky přijde upozornění, bez místa jiné. Tělo dostane nejtmavší cívku,
jméno nejsvětlejší. Volitelné **očko na zavěšení** (`hang`, otvor 3–8 mm, kdekoli na obrysu, tažením v náhledu).
Zadání ho stavělo na skladbě vrstev a chtělo i podstavec; ten tu není – od 10 mm tloušťky většina písmen stojí sama
a stránka to říká.

**Očko** je kroužek na obrysu: poloha v % obvodu po směru hodin od nejvyššího bodu (posuvník), nebo **tažením
v náhledu** – oranžový úchyt jede po obrysu (`viewer.ts` `setMarker`, obrys posílá nástroj jako 120 bodů rovnoměrně
po délce, takže místo v seznamu je rovnou podíl obvodu). Tlačítko „Vrátit očko nahoru“.

**Stránka** (`tools/param.blade.php`, `calc/param.ts`): pět produktů je „rodina“ `shape`
(`ParametricGenerator::FAMILY`). Společná stránka se naučila tři věci, které užijí i další nástroje:
pole, zaškrtávátka a volby mohou patřit do jiné sekce než „Rozměry“ (`PLACE`), text může patřit nástroji, rodině
nebo všem (`param.f.<nástroj|rodina>.<pole>`), a builder může sám říct, které trojúhelníky jsou který díl
(`parts["_pieces"]` – vrstvy barev se dotýkají plochou, podle objemu by je `pieces_of` nerozeznal).
Sekce Barvy ukazuje seznam barev shora dolů: vzorník cívky (klik = okno Barva), barva v obrázku, podíl plochy,
šipky pořadí, sloučení; pod tím větu, jak se návrh vytiskne (jedna barva / N výměn / jen vícemateriálová tiskárna).
Posuvníky fotky se na malém obrázku projeví hned (CSS filtr), model za okamžik.

**Rozcestník `/gifts`** má oddíl „Další dárky na míru“ s kartami všech deseti nástrojů (jen těch, které jsou v katalogu).

**Knihovna**: nová kategorie `colour` (Barevné) s osmi vlastními kresbami v barvách, které mají cívku
(`engines/artwork/colour/_draw.py` je kreslí z prosté geometrie; CC0, řádky v `SOURCES.md`). Pět nástrojů se
otevírá s jednou z nich (`ParametricGenerator::SAMPLE`), klíčenka se jménem „Jana“ – dvě barvy, jedna výměna, tedy
to, co farma tiskne už dnes. První, co návštěvník vidí, je vždy hotová věc.

**Projekt pro slicer s více výměnami**: `ColorChange::addAll` zapíše do projektu Orca / Bambu i PrusaSlicer výměnu
filamentu pro každou barvu (dvě výměny ve stejné vrstvě jsou jedna); `ModelFile::colorChanges()` je čte z návrhu.
S jedinou výměnou se nic nemění (`color_change_mm` zůstává, farma ho zná).

**Ukázky a karty** se kreslí v barvách filamentů i mimo karty (`render_tool.py` bere soubor s barvami dílů).

### Po vánoční sadě (od 8. 10. 2026, jeden nástroj na commit)

| nástroj | adresa | kind | co dělá |
|---|---|---|---|
| Stojánek na tužky ze jména | `/tools/name-organizer` | `name_cup` | jméno je stojánek: písmena rozšířená o 3 mm jsou kapsa, kolem stěna 1,6 mm, dno 2 mm, výška 40–120 mm |
| Miska ve tvaru obrázku | `/tools/shape-tray` | `tray` | obrys obrázku je stěna (8–40 mm), kresba vyrytá do dna, v barvách, nebo hladké dno |
| SVG do STL | `/tools/svg-to-stl` | `logo` (předvolba `extrude`) | obrys SVG nebo obrázku vytažený na 0,6–50 mm, bez destičky, volitelně zkosená horní hrana |
| Ozdoba na navíjecí držák karty | `/tools/badge-reel` | `badge` | obrázek v barvách 25–60 mm, pod ním jméno v jedné z barev obrázku, vzadu prohlubeň na lepicí kolečko |
| Jmenovka ve tvaru s obrázkem | `/tools/nameplate` | `compose` (předvolba `plate`); rychlý formulář `sign` / `shaped` pod `?form=1` | karta otevírá skladbu vrstev; formulář: destička ve 20 tvarech, která se sama zvětší kolem textu, motiv vlevo / vpravo / nad textem, očko na třech stranách |
| 3D nápis, který stojí | `/tools/text` | `sign` (styl `stand`, předvolba `stand`) | silná písmena na patce, 1–3 řádky, obrázek na téže patce; tiskne se vleže |
| Medaile s řetězem | `/tools/medallion` | `medallion` | kruh, hvězda nebo šestiúhelník 50–120 mm s obrázkem či číslem, očko, 0–40 otevřených článků řetězu na téže podložce |
| Organizér ve tvaru obrázku | `/tools/photo-organizer` | `photo_organizer` | vysoká nádobka 40–120 mm podle obrysu obrázku: přihrádky v mřížce, kulaté otvory v plném bloku, nebo jedna kapsa |
| Papel picado z obrázku | `/tools/papel-picado` | `papel` | fotka, kresba nebo silueta vyříznutá v okně tenkého panelu 80–250 mm, prolamovaný okraj v šesti vzorech, zoubky, otvory na šňůru |
| Ozdoba na tašku s otvory | `/tools/bag-charm` | `bag_charm` | obrázek nebo jméno 30–80 mm, vzadu kapsa; vedle se tiskne čep (hlava + dřík), který se prostrčí otvorem tašky a vlepí |
| Stojánek na lístečky se siluetou | `/tools/sticky-notes` | `notes` | miska na bloček 50–105 mm, za ní stojí silueta z obrázku nebo jména, mezi nimi žlábek na tužku; dva díly |
| Držák na gumičky se siluetou | `/tools/hair-tie-holder` | `hair_tie` | sloupek Ø 10–30 × 40–150 mm na podstavci, za ním silueta z obrázku nebo jména; dva díly |
| Stojan na svíčku se siluetou | `/tools/candle-stand` | `candle_stand` | kulatý podstavec s lůžkem pro svíčku ve skle Ø 40–130 mm, za ním silueta z obrázku nebo jména; dva díly |
| Skladba z vrstev | `/tools/compose` | `compose` | až 12 vrstev (text, obrázek z knihovny nebo vlastní, tvar), posun, velikost a otočení tažením v náhledu, každá svým filamentem, o krok výš než ta pod ní; očko nebo hroty zápichu |
| Korálky s písmeny | `/tools/letter-beads` | `beads` | korálek na každý znak (kostka, kulička, srdce, hvězda 8–14 mm), písmeno nahoře, otvor ze strany na stranu |

**Stojánek na tužky ze jména** (`engines/python/name_kinds.py`, obyčejný parametrický nástroj, ne rodina `shape`):
tiskne se nastojato. Oka písmen pod 150 mm² se vyplní, písmena, která se po rozšíření nedotknou, sváže příčka na celou
výšku. Stránka vypisuje nejširší místo kapsy a varuje, kdyby bylo pod 9 mm (u běžných jmen to nenastane, sousední
písmena se slijí). Volitelný podstavec je spodní 3 mm: `color_change_mm` = 3, tedy druhá barva na farmě i v projektu.
Zadání chtělo „každé písmeno je kapsa“ – tak to je u tiskacích písem; u psacího je kapsa jedna souvislá.

**Korálky s písmeny** (`name_kinds.beads`): až 16 znaků, osm v řadě na podložce, mezera = korálek bez písmene. Písmeno je
na horní ploše vyvýšené (díl `text`, druhá barva, `color_change_mm` = výška korálku) nebo vyryté; volitelně vyryté
zrcadlově i do spodní plochy, aby se korálek četl z obou stran (zadání chtělo písmeno „na dvou protilehlých stranách“
– spodní strana leží na podložce, tam jde jen vyrýt). Otvor 1,5–4 mm vede vodorovně v půli výšky; když nad ním a pod
ním nezbývá 1,2 mm, nástroj odmítne slovy. Kulička má seříznutý vršek a spodek. Texty říkají, že malé díly nepatří
dětem do tří let. Sada čísel ze zadání = napsat číslice do textu.

**Miska ve tvaru obrázku** (`tray`, rodina `shape`, větev `dish` v `build()`): podklad je dno, kolem něj stěna podle
obrysu. Obrázek ve dně má tři podoby: **vyrytý** (výchozí – všechny barvy kromě největší se vyříznou 0,6 mm do dna,
jeden díl, jeden filament, vytiskne kdokoli), **v barvách** (vložený zarovno do dna → `multi_material`, protože stěna
stojí ve stejných vrstvách; na farmě objednat nejde a stránka to říká) a **bez obrázku**. Jednobarevná silueta dá
hladkou misku ve světlém filamentu. Obrázek drží odstup od stěny (`frame`). Při té příležitosti opravená chyba
sušenky: okraj těsta nad 4 mm odmítal builder, ač ho formulář dovoloval do 6 mm (meze v `shape_kinds.LIMITS`).

Rozcestník `/gifts` odkazuje i na misku, stojánek, korálky a ozdobu na držák karty.

**Stojánek na lístečky** (`notes`, nový modul `engines/python/stand_kinds.py`, obyčejný nástroj). První ze tří
„siluet na podstavci“ ze zadání. Silueta se tiskne **naležato** (obě strany čisté, žádné podpěry, ať má jakýkoli
tvar) a patkou se zasune do drážky v podstavci – stejně jako stojící logo, od kterého je převzatá hloubka drážky
6 mm a vůle 0,25 mm. Dva díly (`body`, `stand`), každý svou barvou; `use` je ukazuje složené. Podstavec je miska na
bloček (strana + 1 mm vůle kolem, stěna a dno 2 mm, vpředu výřez na palec), za ní blok s drážkou a volitelně žlábek
na tužku. Silueta je jednobarevná: obrázek v barvách na stojící desce by znamenal buď pruhy přes podstavec (výměny
ve výškách platí pro celou podložku), nebo dva tisky – to je práce pro objednávku po dílech, ne pro tento nástroj.
Společné kusy pro další dva nástroje téže skupiny (držák na gumičky, stojan na svíčku): `_figure`, `_slot`,
`_together`.

**Podstavec pro velké písmeno** (`name_letter`, volba „Podstavec“): písmeno dostane patku pod svou nejnižší částí
a vedle něj se vytiskne podstavec s drážkou (hloubka 6 mm, vůle 0,25 mm). Písmeno má pak tloušťku nejméně 8 mm
a **podstavec je přesně tak vysoký jako písmeno silné** – výměna filamentu pro jméno je ve výšce horní plochy
písmene, takže z podstavce nemá co obarvit a tisk zůstává „dvě barvy nad sebou, jedna výměna“.

**Stojan na svíčku** (`candle_stand`, `stand_kinds.py`). Kulatý podstavec vysoký 8 mm s lůžkem hlubokým 3 mm
(průměr sklenice + 1 mm vůle, lem 3 mm), vzadu přechází v blok s drážkou pro siluetu. Zadání chtělo plošinu jako
samostatný díl na kuželovém čepu s vůlí 0,2 mm; udělal jsem **podstavec z jednoho kusu** – není co lícovat a pod
svíčkou se nic nekýve. Předvolbu „3 knoty Ø 103“ jsem nahradil polem pro průměr (příklad s 103 mm je mezi ukázkami).
Texty říkají třikrát totéž, protože na tom záleží: **jen pro svíčku ve skle nebo LED svíčku, materiál PETG**;
plast vedle holého plamene nemá co dělat. Jak moc se dno skla zahřeje, jsem neměřil.

**Držák na gumičky** (`hair_tie`, `stand_kinds.py`). Zadání chtělo vodorovné rameno Ø 12 mm vycházející ze
siluety. Udělal jsem **svislý sloupek** se zaobleným vrškem, který je jeden kus s podstavcem: silueta se tiskne
naležato, takže rameno by muselo být třetí díl nalepený do otvoru v desce a celou váhu gumiček by nesl ten spoj;
sloupek se tiskne nastojato bez podpěr, gumičky z něj nepadají a nic se nelepí. Podstavec má nejméně 70 × 60 × 8 mm
a aspoň 80 % šířky siluety, silueta stojí nad jeho středem (`_slot_x`; totéž nově u stojánku na lístečky).

**Skladba z vrstev** (`compose`, `engines/python/compose_kind.py`, stránka `/tools/compose`). Věc z více prvků:
až dvanáct vrstev, každá text (jedno ze třiceti písem), obrázek z knihovny nebo tvar (tři obyčejné a destičky
z `engines/shapes/`), s polohou, šířkou, otočením a filamentem.

- *Tisk:* vrstvy leží na sobě v pořadí seznamu jako barvy obrázku – pod každou se nižší doplní, takže každá vrstva
  tisku má jeden filament a barvy se mění ve výškách (díly `layer_<n>`, `color_changes`, `part_colors` u uloženého
  návrhu, tedy totéž, co farma a projekty pro slicer už umějí). Co leží odděleně, spojí můstek ve spodní vrstvě.
  Základ přidá očko nebo dva hroty zápichu.
- *Stránka:* seznam vrstev (nahoře ta nejvyšší) s pořadím, skrytím, zdvojením a smazáním; pod ním pole vybrané
  vrstvy; tři předvolby na začátek (jméno na mraku, zápich „2 · Olivia“, srdce se jménem). Přidání, úpravu textu,
  posun a změnu pořadí jsem zkoušel v prohlížeči. Barvy předvoleb jsou pojmenované („white“) a server je převede na
  nejbližší cívku farmy.
- *Tažení v náhledu:* klepnutí na prvek v náhledu vybere jeho vrstvu a kolem ní se objeví rámeček
  (`Viewer.setFrame`). Tažení uvnitř rámečku vrstvu posune, roh mění šířku (kolem středu), kolečko nad rámečkem
  otáčí; u ukazatele běží hodnota a posuvníky jdou s ní. Během tažení se hýbe jen rámeček, model se přestaví po
  puštění (jeden dotaz místo desítek – náhled trvá 0,3–0,5 s a po každém přestavění se posune počátek souřadnic).
  Mimo rámeček se dál otáčí pohled. Zkoušeno v prohlížeči skutečnými událostmi myši: výběr klepnutím, posun,
  zvětšení 18 → 37 mm, otočení, otáčení pohledu vedle rámečku. **Nezkoušeno na dotykové obrazovce.**
- *Vlastní obrázek jako vrstva:* vrstva „Obrázek“ bere i nahraný soubor (SVG, PNG, JPG – stejné okno jako jinde:
  Nahrát · Knihovna · Moje obrázky). Vrstva má jeden filament, takže z obrázku zůstane silueta; u SVG se berou
  všechny výplně jako plné (bílý kruh uvnitř tvaru díru neudělá – stejně jako u nástroje Logo). Uložený návrh si
  drží vlastní kopii každého takového obrázku (`files/<uuid>/artwork-<n>.*`, reference `file:<uuid>:<n>`, nový tvar
  v `Artwork::REF`), takže se dá znovu otevřít i poté, co nahrané soubory po 30 dnech zmizí. Zkoušeno testem
  i v prohlížeči (nahrání, výběr z „Moje obrázky“, vrstva v náhledu). **Fotku jako vrstvu jsem nezkoušel** – projde
  stejným prahováním jako u loga a u fotky s pozadím z ní nejspíš bude skvrna.
- *Produkty formulářů jako skladba:* skladba má předvolbu pro zápich, jmenovku, klíčenku, ozdobu a velké písmeno
  (`topper`, `plate`, `keyring`, `bauble`, `initial`; `ParametricGenerator::COMPOSED`).
  **Karty jmenovky a klíčenky otevírají rovnou skladbu** (rozhodnutí Romana z 8. 10., předané koordinující session):
  `/tools/nameplate` a `/tools/keychain` jsou skladba s předvolbou `plate` / `keyring` pod vlastním názvem, texty
  a ukázkami té karty. Formulář, kterým adresa byla dřív, na ní zůstal: otevře ho `?form=1` (odkaz „Otevřít rychlý
  formulář“ pod volbami) a sám se otevře návrhu, který jím vznikl (`/tools/keychain?from=<uuid>` u návrhu druhu
  `keychain`). Je to kvůli tomu, co skladba neumí: klíčenka z obrázku ve více barvách a destička, která se sama
  zvětší kolem textu. Routa to říká třetím výchozím údajem `form` (druh, nebo druh:předvolba); úvodní věta formuláře
  je `param.<nástroj>.lead_form`. Zápich, ozdoba a velké písmeno zůstávají formuláři a na skladbu jen odkazují větou
  „Chcete víc textů a obrázků nebo vlastní rozložení?“; odkaz nepřenáší, co už člověk napsal – otevře vzor.

**Vložka do zásuvky podle fotky – hotová, ale mimo katalog** (`insert`, nový modul `engines/python/sheet_kinds.py`,
stránka `/tools/drawer-insert`, `'available' => false`). Věci položené na list A4 a vyfocené shora dostanou v tácu
kapsy ve svém tvaru.

- *Jak to měří:* list je měřítko. Na fotce se najde jako největší světlá bezbarvá plocha, jeho čtyři rohy se
  narovnají na 210 × 297 mm (naležato či nastojato, jak leží) a co je uvnitř tmavší nebo barevnější než papír, je věc.
  Okraj listu 4 mm se nečte (stíny papíru), drobky pod 40 mm² se zahodí.
- *Co z toho vznikne:* každá věc kapsa podle obrysu s vůlí 0,3–3 mm, hluboká 4–40 mm nad dnem, u každé půlkulatý
  výřez na prst; tác o okraj širší než věci dohromady. Stránka vypíše, kolik věcí našla a jak jsou velké, takže
  chybné měření je vidět dřív, než se cokoli tiskne.
- *Proti zadání:* hloubka je jedna pro všechny kapsy, ne pole na každou zvlášť.
- *Co je ověřené:* na kreslených „fotkách“ (stůl, list nakřivo, věci známých rozměrů, rozmazání) vycházejí rozměry
  do 1,5 mm; fotka bez listu, prázdný list a SVG místo fotky dostanou srozumitelnou hlášku. **Co ověřené není:**
  skutečná fotka z telefonu – stíny věcí, lesklé a světlé předměty na bílém papíře, světlý stůl pod listem, zkreslení
  objektivu, fotka nad 5 MB (limit nahrávání). To jsou přesně ty věci, na kterých se takové měření láme, a kreslená
  fotka je neumí napodobit. Zkouška: vyfotit nůžky, klíč a tužku na A4 a porovnat vypsané rozměry s pravítkem.

**Ozdoba na brčko a otvírák plechovek – hotové, ale mimo katalog** (`straw`, `opener`, rodina `shape`,
`'available' => false` v `config/tools.php`). Stránky existují a fungují od začátku do konce, jen na ně nevede
karta: `/tools/straw-topper` a `/tools/can-opener`. Zadání říká, že mechanické věci jdou do katalogu až po zkušebním
tisku, a klip na brčko jmenuje výslovně.

- *Ozdoba na brčko:* na obrysu je **klip** – trubka kolem brčka (vůle 0,4 mm, stěna 1,6 mm, délka 14 mm) otevřená
  nahoře na 60 % průměru, ležící na podložce. Stojí vždy svisle vedle obrázku (brčko se drží svisle), na jazýčku
  destičky, ať obrys v tom místě běží jakkoli. Brčko vede vedle ozdoby, jeho konec zůstává volný. **K ověření tiskem:**
  jestli klip brčko drží a nepraská při nasazení, a jak se vytiskne převis horních okrajů trubky (53° od svislice,
  bez podpěr).
- *Otvírák:* na obrysu je **jazýček** – klín 14 mm dlouhý, u kořene silný jako destička, na špičce 1,2 mm. **K ověření
  tiskem:** jestli se špička dostane pod očko plechovky a jestli jazýček z PLA při páčení vydrží.
- Klip i jazýček se v náhledu táhnou po obrysu jako očko (`eye_pos`); kód: `_clip`, `_tongue`, `_placed`.
- Až budou vyzkoušené: `'available' => true`, texty pro SEO do `lang/*/tools_seo/`, `php artisan
  matplace:tool-examples <nástroj>` a `--card`, a přidat je do `KINDS` v `tests/Feature/ShapeToolsTest.php`.

**Ozdoba na tašku s otvory** (`bag_charm`, rodina `shape`; „Bogg Bag Charm Builder“ předlohy). Zadání chtělo čep
Ø 9–11 × 8 mm na zádech ozdoby a samostatnou zátku. Čep na zádech nejde: ozdoba se tiskne lícem nahoru (barvy
ve výškách), čep by mířil do podložky. Proto obráceně: **v zádech je kapsa** (týž kód jako kapsa na magnet, hloubka
3 mm) a **čep je samostatný kus** – hlava o 8 mm širší než dřík zůstane uvnitř tašky, dřík projde otvorem a vlepí se
do kapsy. Tiskne se hlavou dolů vedle ozdoby a patří k dílu `body`; je vyšší než ozdoba, takže jeho konec vyjde
v poslední barvě obrázku (zmizí v kapse). Návštěvník zadá **průměr otvoru a tloušťku stěny své tašky**; čep je
o 0,6 mm tenčí než otvor. **Předvolbu „taška Bogg“ jsem neudělal:** rozměr otvoru té tašky neznám z ničeho, čemu by
se dalo věřit, a vymyšlené číslo pod cizí značkou by bylo horší než žádné. Až ho někdo změří, je to jedna předvolba.

**Papel picado** (`papel` v `creative_kinds.py`, obyčejný nástroj, ne rodina; „Photo to Papel Picado“ předlohy).
Panel je jeden plochý obrys vytažený na 0,8–2 mm: deska, v ní okno s obrázkem, kolem okraj se vzorem, dole zoubky
s dírkou, nahoře dva otvory na šňůru.

- *Co je papír a co díra:* tmavá místa obrázku zůstávají, světlá se vyříznou (volbou obrátit). **Fotku** čte vlastní
  cesta (`_papel_photo`: výřez na poměr okna, automatický kontrast, rozostření podle „Zjednodušení fotky“, práh
  Otsu posunutý posuvníkem „Kolik zůstane papíru“, úklid toho, co tryska nevytiskne) – `shape2d.raster` fotky
  odmítá, protože pro siluety je to chyba. **SVG** se do okna vloží celé a jeho vyplněné tvary jsou papír.
- *Spojky* (`_papel_ties`): kus papíru, který by po vyříznutí okolí nic nedrželo (lebka v okně, zornice), dostane
  tenký svislý proužek přes díru, ve které leží – jen přes ni, ne přes celý panel jako u šablony – a od 25 mm
  i vodorovný. Proužky končí na obrysu kusu, takže neprocházejí otvory vyříznutými v něm. Stránka píše, kolik jich je
  a kolik procent plochy je pryč; nad 70 % varuje, že panel bude křehký.
- *Okraj:* šest vzorů (květy, kosočtverce, puntíky, srdíčka, lístky, hvězdy) kreslí `_papel_unit` přímo v kódu, ne
  ze souborů v `engines/shapes/papel/`, jak říkalo zadání: jsou to tři řádky geometrie na vzor a měřítko se řídí
  šířkou okraje.
- *Ukázkový motiv:* do knihovny přibyla **cukrová lebka** (`holidays/sugar-skull.svg`, vlastní kresba,
  `_draw_skull.py` vedle ní) – portrét cizího člověka jsem jako ukázku přibalit nechtěl a neměl kde vzít.
- Zadání chtělo „barvy po vrstvách“; panel je jednobarevný (girlanda se skládá z panelů různých barev, tak jako
  papírová). Náhled 0,45 s u kresby z knihovny (celý požadavek); u fotky trvá samotná stavba 0,4 s včetně importu `scipy`,
  celý požadavek jsem neměřil.
- **Neověřeno:** na skutečné fotce člověka jsem to nezkoušel, jen na kreslené tváři se dvěma očima; jak dopadne
  portrét s vlasy, stíny a pozadím, ukáže až první nahraná fotka. Tisk tenkých spojek 1,2 mm na délku 20–30 mm také.

**Organizér ve tvaru obrázku** (`photo_organizer`, rodina `shape`) je miska (`tray`) vytažená do výšky: stěna podle
obrysu, dno, a uvnitř (`_inside` v `shape_kinds.py`) buď **mřížka přepážek** rozdělená rovnoměrně na buňky kolem
zadané velikosti, nebo **plný blok s kulatými otvory** ve včelí plástvi (kartáčky, fixy), nebo nic. Jedna barva, jeden
díl, obrázek slouží jen jako obrys. Stránka vypisuje počet přihrádek či otvorů a hloubku. Otvory jsou vrtané do
plného bloku, ne do víka: víko nad dutinou by se tisklo na podpěrách. **Ze zadání zbývá druhý režim** – předměty
vyfocené na listu A4 a tác s kapsami podle jejich obrysů; není udělaný (měřítko z listu a segmentace předmětů je
samostatná práce, viz §7).

**Medaile s řetězem** (`medallion`, rodina `shape`). Destička je kruh, hvězda nebo šestiúhelník s obrázkem
v barvách, číslem nebo jménem a očkem (otvor 5–8 mm, aby jím prošel článek). **Články řetězu** jsou otevřené ovály
30 × 18 mm s příčkou 4 mm a mezerou uprostřed delší strany (tam řetěz při tahu netáhne); mezera je o 0,4 mm užší než
článek, soused do ní má zacvaknout. Zadání chtělo díl `links`; udělal jsem články součástí dílu `body` a stejně
vysoké jako destička – jinak by jejich vršek vyšel v barvě první výměny (výměna ve výšce platí pro celou podložku)
a řetěz by přidal filament. Leží vedle medaile a nad ní, nejvýš sedm v řadě, takže i medaile 120 mm se 40 články je
jedna podložka 228 × 216 mm. Medaile zůstává v rohu podložky, aby souřadnice očka pro tažení v náhledu platily.
**Zacvaknutí článků je odhad** (0,4 mm přesahu na příčce 4 × 4 mm z PLA): jestli jdou spojit rukou a nepraskají,
ukáže až tisk; kdyby ne, je to jedno číslo (`LINK` v `shape_kinds.py`).

**Stojící nápis** („Text Maker“ předlohy; karta `/tools/text` = cedulka se stylem `stand`). Text je jeden plochý
obrys vytažený do hloubky (pole Tloušťka, nově do 30 mm): písmena, pod posledním řádkem **patka** (3 mm pod účařím,
pohltí i to, co visí pod ním), pod každým řádkem nad ním **příčka**, která sahá k velkým písmenům řádku pod sebou. Co
by přesto zůstalo ve vzduchu (čárky, tečky, obrázek nad textem), přichytí `shape2d.joined`; varuje se jen u celého
písmene nebo obrázku, ne u každé čárky. Tiskne se vleže na zádech bez podpěr (`all`), náhled ho ukazuje stojící
(`use`). Obrázek vedle textu stojí na téže patce a zapustí se do ní tak hluboko, aby držel aspoň šířkou 6 mm (srdce
stojí na špičce). Nástroj varuje, když je hloubka pod 18 % výšky – **to číslo je odhad, ne výsledek zkoušky**;
dokud Roman nápis nevytiskne, je to jediné, co o stabilitě víme. `shape2d.text` k tomu nově vrací polohu řádků
(`rows`: odkud kam, účaří, výška verzálek). Cedulka má třetí řádek ve všech stylech (texty pod nástroji opraveny
z „dva“ na „tři“).

**Cedulka: tvary destičky, motiv, strana očka** („Nameplate Maker“ předlohy; karta `/tools/nameplate` je cedulka
otevřená předvolbou `shaped`, stejně zapojená jako SVG do STL). Všechno je v nástroji `sign`, takže to má i původní
stránka `/tools/sign`.

- *Sedmnáct kreslených tvarů* k obdélníku, zaoblenému obdélníku a oválu: srdce, hvězda, mrak, kost, šestiúhelník,
  stuha, šipka, domek, auto, kočka, bonbon, kytka, štít, visačka, bublina, kruh, ryba. Jsou to naše vlastní kresby
  (`engines/shapes/_draw.py` je skládá z kruhů a mnohoúhelníků a zapisuje `engines/shapes/<tvar>.svg` a dlaždice
  `public/img/shapes/`); další tvar = další funkce tam, jméno v `CHOICES['sign']['shape']` a text `param.o.sign.<tvar>`.
  Cizí SVG s jedním vyplněným obrysem funguje také.
- *Text se do tvaru vejde vždy.* Nezmenšuje se text, zvětšuje se tvar: `shape2d.room` najde v obrysu největší
  obdélník s poměrem stran textu (s okrajem) a tvar se zvětší tak, aby ten obdélník byl právě text. Proto kost nebo
  šipka vycházejí dlouhé (úzký dřík) – stránka to vysvětluje v otázkách. Test to ověřuje u každého tvaru: rozdíl
  objemu mezi vystouplým a zapuštěným písmem musí být stejný jako na obdélníku (písmo přečnívající přes okraj by se
  nedalo vyrýt).
- *Rychlost:* první verze brala čtečku SVG a `scipy` a náhled zpomalila z 0,45 na 0,87 s – skoro celé to byl import
  těch dvou knihoven. Naše tvary se proto čtou vlastními třemi řádky a `shape2d.room` je jen numpy a PIL (půlením
  výšky, 300 buněk); tvarovaná cedulka trvá 0,45 s jako obyčejná.
- *Motiv vedle textu:* obrázek z knihovny nebo vlastní (`artwork`), vlevo, vpravo, nad textem (`motif_at`). Je vysoký
  jako text (nad textem řádek a půl) a dál se s ním zachází jako s dalším písmenem: zvedá se, rytí se, tiskne se
  druhou barvou, u jména bez destičky ho spojí můstek.
- *Očko vlevo, vpravo, nahoře* (`ring_at`, i u jména bez destičky). Vlevo je přesně to, co cedulka dělala dosud. Na
  srdci sedí horní očko v zářezu.
- Formulář: tvary jsou dlaždice s obrysem, ne dvacet slov; `PLACE` jde zadat i pro nástroj mimo rodinu.

**Třicet písem pro všechny textové nástroje** (zadání chtělo 20+, předloha jich má 29). K původním čtyřem (DejaVu
Sans, Serif, Mono a Pacifico; jejich klíče `sans`, `serif`, `mono`, `script` zůstávají, nesou je uložené návrhy)
přibylo 26 rodin z Google Fonts, všechny pod SIL OFL 1.1: Montserrat, Oswald, Bebas Neue, Anton, Archivo Black, Russo
One, Comfortaa · Playfair Display, Alfa Slab One, Abril Fatface · Lobster, Caveat, Dancing Script, Great Vibes,
Sacramento, Kaushan Script, Courgette, Patrick Hand, Amatic SC · Bangers, Titan One, Paytone One, Bungee, Righteous,
Baloo 2 · Press Start 2P.

- *Co je kde:* soubory v `engines/fonts/` (7,7 MB, beze změny, licence každé rodiny vedle jako `<Rodina>-OFL.txt`,
  přehled se zdroji v `engines/fonts/SOURCES.md`), seznam `ParametricGenerator::FONTS` (klíč → soubor, název,
  skupina), `choicesOf($kind)` = co nástroj nabízí (jeho vlastní písma napřed, první je výchozí, pak všechna ostatní).
  Python už písmo nekontroluje, cestu k souboru dostává ze serveru.
- *Jen řezy, které se tisknou:* u rodin, které Google vydává jako jeden proměnný soubor (Montserrat, Oswald, Comfortaa,
  Playfair Display, Caveat, Dancing Script, Baloo 2), čte `shape2d.text` obrysy v nejtučnější váze
  (`getGlyphSet(location=…)`); soubor se nemění, takže odpadá otázka vyhrazených názvů písem v OFL. Tenká psaná písma
  (Great Vibes, Sacramento) jsou v nabídce, protože je zadání jmenuje; u malého textu na ně platí stávající varování
  o tenkých čarách.
- *Každé písmo umí češtinu a španělštinu.* Vyřadil jsem rodiny, kterým chybí ě, č, ř, ů, ň, ť, ď (Fredoka, Lilita One,
  Concert One, Cookie, Passion One, Carter One), a ty, které nejsou pod OFL, ale pod Apache (Satisfy, Chewy, Luckiest
  Guy ze seznamu v zadání). Test v každém písmu vysází „Žluťoučký kůň“ a „¿Señor Ďáblík?“ a nesmí chybět znak.
- *Výběr na stránce* (`resources/views/tools/_fonts.blade.php`): dlaždice na písmo s jeho názvem vysázeným v něm,
  po skupinách (bezpatková, patková, psaná rukou, ozdobná, strojová a pixelová), skupina výchozího písma první.
  Obrázky dlaždic (`public/img/fonts/<klíč>.svg`, 3–18 kB, celkem 256 kB) kreslí `php artisan matplace:font-previews`
  z těch samých obrysů, ze kterých vzniká model – stránka nenačítá žádný webový font. Písmo velkého písmene
  (`letter_face`) a korálky (`OWN_FACES`) zůstávají u svých tří tučných.
- Náhled se nezpomalil (cedulka v Lobsteru 1,1 s lokálně jako v DejaVu; samotné vysázení textu 10–15 ms).
- Texty pod jedenácti nástroji ve třech jazycích říkaly „čtyři písma“; říkají „třicet“.

**Ozdoba na navíjecí držák karty** (`badge`, rodina `shape`; „Image to Badge Reel“ předlohy). Tři věci jsou jinak,
než říkalo zadání, a proč:

- *Jméno pod obrázkem* (`_caption` v `shape_kinds.py`) se nepřidává jako další barva. Připojí se k té barvě obrázku,
  která se světlostí nejvíc liší od podkladu, a barvy pod ní ho nesou. Návrh se jménem má proto stejné díly, stejný
  počet filamentů a stejné výměny jako bez něj – jinak by jméno stálo ve stejné vrstvě jako nejnižší barva obrázku
  a z tisku „výměnou ve výškách“ by byl tisk pro AMS. Cena za to: jméno a ta barva obrázku mají vždy stejnou cívku.
  Jméno visí pod nejnižším místem obrázku nad sebou (u hvězdy mezi cípy), je nejvýš tak široké jako obrázek a velká
  písmena mají nejvýš 7 mm; pod 3 mm nástroj varuje. V kruhu se obrázek se jménem zmenší, aby se vešly oba; pod celou
  fotku v kruhu se jméno nevejde a nástroj to řekne.
- *Vzadu není nákružek, ale prohlubeň* (Ø 10–30 mm, výchozí 19; hloubka 0,4–2, výchozí 0,8; jde vypnout). Ozdoba se
  tiskne lícem nahoru, nákružek 1,5 mm na zadní straně by ležel na podložce a celá ozdoba by nad ním visela na
  podpěrách. Prohlubeň se tiskne čistě, schová tloušťku lepicího kolečka nebo suchého zipu a vystředí ozdobu. Je to
  týž kód jako kapsa na magnet (`mount` = `glue` | `none`).
- *Šířka 25–60 mm* místo 30–50: čelo běžného držáku má kolem 32 mm, menší ozdoby se dělají také.

Pro další nástroje rodiny: `ParametricGenerator::CAPTIONED` = nástroje, kde text nejde místo obrázku, ale pod něj
(stránka otevřená se jménem v adrese si nechá ukázkový obrázek); texty rodiny předávané skriptu jde přepsat pro jeden
nástroj klíčem `param.shape.<klíč>.<kind>` (tak má jmenovka vlastní větu o prohlubni); `ModelFile::printHints()` už
nepotřebuje nový řádek pro každý produkt rodiny.

**SVG do STL** (klíč katalogu `svg_to_stl`) není nový generátor, ale nástroj Logo otevřený předvolbou `extrude`
(provedení „Vyříznutý tvar“, 5 mm) a s kočkou z knihovny, aby stránka začínala hotovou věcí. Hledá se to pod jiným
slovem než logo, proto má vlastní adresu, kartu, texty a příklady; uložený návrh je dál `kind = logo`, takže úprava
návrhu, objednávka i stažení jdou stejnou cestou. Jak je to zapojené, aby to šlo zopakovat pro další „nástroj =
jiný nástroj s předvolbou“: trasa nese `kind`, `as` (klíč katalogu, z něj titulek, úvod `param.<as>.lead`, SEO
a karta) a `preset`; `ToolsController::param` je předá stránce, `param.ts` vezme předvolbu z adresy, jinak tu ze
stránky; `seo.kind` v `config/tools.php` říká, kterým generátorem se kreslí příklady; `SAMPLE[<as>]` je výchozí
obrázek. Logu při tom přibylo: tloušťka do 50 mm (bylo 10), zkosená horní hrana u vyříznutého tvaru (čtyři
schody po vrstvě, nejvýš 0,8 mm) a formulář schovává, co k provedení nepatří (tvar, tloušťka a okraj destičky jen
u reliéfů, výška podstavce jen u stojícího loga). Náhled 0,46 s. DXF ani obrysy bez výplně nástroj nečte – texty
to říkají a radí převod na obrysy.

## 2. Rozhodnutí a proč

1. **Produkt = vlastní kind**, ne jeden kind `shape` s polem `product` (tak to psalo zadání). Meze a výchozí hodnoty
   se u produktů liší (náušnice 10–60 mm, podtácek 80–120) a stávající stroj má meze na kind; uložený návrh se
   podle kindu vrací na svou stránku („změnit návrh“ funguje bez jediné řádky navíc). Builder je jeden.
2. **Barvy nad sebou jako výchozí, zarovno a lem jako volba.** Farma i projekty dnes znají jen výměnu filamentu ve
   výšce; barvy vedle sebe v jedné vrstvě by nešly ani objednat, ani vytisknout na tiskárně s jednou tryskou.
   Proto i podtácek začíná „nad sebou“ s krokem 0,4 mm (zadání chtělo zarovno) – rovný vršek je jedno zaškrtnutí,
   ale stránka u něj říká, co potřebuje.
3. **Krok mezi barvami po 0,2 mm, nejmíň 0,4** (zadání 0,3–1): barva končí tam, kde končí vrstva, a dvě vrstvy
   kryjí barvu pod sebou.
4. **Podklad v nejnižší barvě obrázku**, ne tmavý obrys kolem (tak vypadá předloha). Tmavý obrys stojí cívku a výměnu
   navíc; je to jeden klik na vzorník podkladu.
5. **Mřížka 560 buněk** místo 360 (limit siluet): obrysy kreseb musí přežít. Trasování je přes `find_contours`,
   ne přes sjednocení řádků obdélníků, takže to času nepřidalo.
6. **Automatická cívka jen z jednoho plastu** (toho, kterého je skladem nejvíc): jeden tisk je jeden druh plastu.
7. **Očko je součást podkladu** a díra jde skrz všechny barvy; poloha po 0,5 %.
8. **Kategorie „Hračky a hry“** má první nástroj (sušenku); test, který hlídal, že prázdná kategorie nemá filtr, to
   teď ověřuje na katalogu bez ní.
9. **Test `ToolPageTest::test_verified…`** padal už na `main` (od 7. 10. mají tři nástroje v configu datum ověření
   a test čekal katalog bez štítků). Test si teď data sám vynuluje; chování hlídá dál.

## 3. Co se na farmě vytiskne a co ne

Když tahle větev vznikala, uměla farma jednu nebo dvě barvy (jedna výměna ve výšce). Víc výměn postavila souběžně
jiná session na větvi `feature/farm-colors` (z `b070caf`; popis v `docs/FARM-COLORS.md` tamtéž): objednávka nese
seznam výměn, úvodní stránka objednávky nabídne cívku pro každou výměnu a předvybere ty z návrhu, `GcodeSlot` vloží
`T<n>` do každé výšky. Z návrhu čte to, co tu vzniká: `ModelFile::colorChanges()` (`z`, `hex`, `code`) a
`tool_params.part_colors.body.hex`. Limit je **čtyři různé cívky v jednom tisku** (`FarmOrder::MAX_COLORS`); barva
se smí vrátit (A, B, A) a nestojí cívku navíc.

Texty nástrojů a SEO stránek to říkají od commitu „four colours“ na této větvi – **ten smí do `main` jen spolu
s `feature/farm-colors`**, jinak by sliboval, co farma neumí.

| návrh | na farmě | ke stažení |
|---|---|---|
| jedna barva | ano | STL, projekt |
| 2–4 různé cívky nad sebou | ano, cívku pro každou barvu zákazník potvrdí při objednávce | projekt s výměnami, STL po barvách |
| 5–8 různých cívek nad sebou | ne; stránka nástroje to řekne a radí méně barev nebo sloučení | projekt s výměnami, STL po barvách |
| zarovno / lem (barvy v jedné vrstvě) | ne | STL po barvách (projekt je jednobarevný) |

Stránka nástroje se rozhoduje podle `notes.filaments` (počet různých cívek) a `notes.multi_material`.
**Vícebarevný tisk z těchto nástrojů se na farmě ještě netiskl** – první zkouška je tříbarevný přívěsek po nasazení.

## 4. Rychlost

Čas požadavku `POST /api/tools/param/preview` s díly (`pieces`), medián z pěti, výchozí nastavení a obrázek
z knihovny, lokálně (PHP vestavěný server na Windows, 7. 10. 2026):

| nástroj | požadavek | STL |
|---|---|---|
| přívěsek, duch 45 mm | 1,36 s | 107 kB |
| náušnice, srdce 32 mm | 1,35 s | 111 kB |
| ozdoba, perníček 80 mm | 1,35 s | 168 kB |
| magnetka, tlapka 60 mm | 1,35 s | 95 kB |
| podtácek, sněhulák 100 mm | 1,36 s | 136 kB |
| přívěsek ze jména (bez obrázku) | 0,74 s | 214 kB |
| cedulka pro srovnání (N.md: 0,71 s) | 0,74 s | 110 kB |

Samotný `param_tool.py` s obrázkem běží 0,7–0,9 s (fotka v osmi barvách na 120 mm: 0,89 s). Po zjednodušení obrysů
(bod na desetinu buněk) má model 2–5 tisíc trojúhelníků; předtím 14 tisíc.

**Na produkci** (matplace.com, `main` 5355fa3, 7. 10. 2026 večer, medián z pěti, stejný požadavek):

| nástroj | požadavek | STL |
|---|---|---|
| přívěsek, duch | 1,26 s | 107 kB |
| podtácek, sněhulák | 1,28 s | 136 kB |
| sušenka, perníkový panáček | 1,31 s | 400 kB |
| velké písmeno „Ela“ | 0,82 s | 137 kB |
| perníček „Ela“ | 0,59 s | 262 kB |
| cedulka pro srovnání | 0,49 s | 110 kB |

**Cíl „do 1 s“ nástroje s obrázkem neplní** ani lokálně, ani na produkci (1,3 s + 0,35 s prodleva před dotazem);
nástroje se jménem ano. Můj odhad „kolem 0,9 s“ z první verze tohoto dokumentu byl špatně. Kam čas jde (lokální
profil): import `scipy.ndimage` 0,27 s, čtení SVG 0,1–0,15 s, barvy a obrysy 0,2 s, zbytek start Pythonu a PHP.
Po měření jsem zrychlil čtení SVG (body celé křivky jedním voláním, stejné obrysy na desetinu mm², o ~0,04 s na
obrázek) – to v číslech výše ještě není. Dál by pomohl jen běžící proces místo nového Pythonu na každý náhled, což je
věc `feature/perf`, ne této větve.

## 5. Co není ověřené

- **Nic z toho se netisklo.** Geometrie je ověřená výpočtem (testy: objemy, rozměry, díly, výšky výměn), ne tiskem.
  K vyzkoušení na farmě: přívěsek 45 mm ve dvou barvách (očko Ø 3, stěna 2 – drží?), náušnice 30 mm (tloušťka 2,4),
  magnetka s kapsou Ø 10 × 2 na lepení (vůle 0,2) a nalisování (0,05), podtácek 100 mm s drážkami. Štítek „ověřeno
  tiskem“ žádný z deseti nemá. U zápichu je k vyzkoušení hlavně pevnost hrotů (4 × 3 mm, 60 mm).
- **Projekt s více výměnami** hlídá test (`ColorChangeTest`: tři řádky ve správném pořadí, Orca i Prusa); ve
  skutečné Orce ani PrusaSliceru jsem ho neotvíral. Jedna výměna je ověřená z dřívějška (N.md §8).
- **Tažení očka a kreslení polevy** jsem zkoušel skriptem v headless Chrome (úchyt se chytí, tah se nakreslí, pošle
  a objeví jako díl polevy), ne rukou a ne na dotykovém displeji. Během tahu je čára tenká (1 px); jestli je na světlé
  sušence dost vidět, ukáže až ruka.
- **Fotky lidí a zvířat**: postup je dělaný pro kresby a loga. Fotka projde (vybere hlavní barvy), ale výsledek je
  plakátový; na portréty bude filament‑art ze session 3.
- Barvy ukázek a karet jsou z mého lokálního katalogu cívek (37 obyčejných PLA+ skladem). Na produkci se obrázky
  nepřekreslují samy.
- **Nástroje přidané 8. 10.** (SVG do STL, ozdoba na držák karty, jmenovka ve tvaru, stojící nápis, třicet písem) jsou
  ověřené stejně: výpočtem a pohledem na náhled v prohlížeči, ne tiskem. Co ukáže až tisk: jestli prohlubeň Ø 19 ×
  0,8 mm na zádech ozdoby sedí na lepicí kolečko a strop nad ní se netrhá; jestli jméno pod obrázkem s písmeny do 7 mm
  vyjde čitelně; jestli stojící nápis stojí při hloubce pětiny výšky (nástroj podle toho varuje); jak se tisknou
  tenká psaná písma (Great Vibes, Sacramento) pod 30 mm; jestli články řetězu medaile jdou zacvaknout do sebe. Písma jsem ověřil na úplnost znaků a na to, že z nich
  vznikne těleso, ne na to, jak vypadají vytištěná.
- **Proměnná písma na serveru:** čtení v nejtučnější váze potřebuje fontTools ≥ 4.38. Lokálně je 4.62; na serveru
  je podle koordinující session 4.65 (sám jsem to neviděl).

## 6. Nasazení (Roman)

Bez migrace, bez nových balíčků v `/opt/matplace-py` (scikit-image tam je), bez nových klíčů `.env`. Proměnná písma
(od 8. 10.) potřebují fontTools 4.38 nebo novější (`/opt/matplace-py/bin/python -c "import fontTools; print(fontTools.version)"`;
lokálně 4.62).

```
git pull            # feature/tools-shapes, nebo main po slití
npm ci && npm run build
php artisan optimize
systemctl restart php8.2-fpm matplace-worker
```

S gitem jdou: `engines/artwork/colour/` (8 SVG + `_draw.py`), `public/img/tools/{ornament,gingerbread,cookie,topper,name_letter,charm,keychain,earrings,magnet,coaster}-*`,
`public/img/tool-examples/…-{1,2,3}.png` (a totéž pro nástroje přidané po 8. 10.: `name_cup`, `beads`, `tray`, `svg_to_stl`, `badge`, `nameplate`, `text`, `medallion`, `photo_organizer`, `papel`, `bag_charm`, `notes`, `hair_tie`, `candle_stand`, `compose`; dále `public/img/fonts/` a `public/img/shapes/`). Po nasazení projít `/tools` (deset nových karet), `/gifts` (oddíl „Další dárky na míru“), `/tools/cookie` (Kreslit polevu, tah myší a prstem na mobilu), `/tools/charm` (táhnout
očko, změnit cívku barvy, šipky pořadí, sloučit), `/tools/magnet` (předvolby magnetu), „Pokračovat k ceně“ a
u dvoubarevného návrhu objednávku na farmě.

Poznámka k tomuhle PC: `C:\matplace-app\node_modules` je od 7. 10. 07:37 prázdný (zmizel při úklidu worktree, které
na něj měly odkaz), takže `npm run build` nejde v žádném worktree, který tam odkazuje. V `C:\matplace-shapes-wt`
jsem odkaz nahradil vlastním `npm ci`; sdílený adresář obnoví `npm ci` v `C:\matplace-app`.

**Nasazeno 7. 10. 2026 v 18:27 UTC** (nasazovala session, která stavěla `feature/farm-colors`; podrobnosti v
`docs/FARM-COLORS.md` §5): `main` 5772959 = tato větev po `a764dcf` slitá s `feature/farm-colors`, jedna migrace
(`farm_orders.color_changes`, ne z této větve), odstávka 11 s. Po nasazení jsem ověřil, že `/tools`, `/gifts` a
stránky nových nástrojů ve třech jazycích odpovídají 200 a že náhled na produkci přiřazuje barvám skutečné cívky
(duch: `02_PLA+_bily`, `01_PLA+_cerny`, `04_PLA+_ruzovy`). Zkušební tisk je na Romanovi.

## 7. Co ze zadání session 1 zbývá

Stav k 8. 10. 2026 v noci; celá sada testů naposledy na commitu db4f611 (513 testů, bez chyby, 2 přeskočené,
1 varování, které tu bylo už předtím). V katalogu je ze zadání 25 nástrojů (deset z vánoční sady, viz §1,
a patnáct z tabulky „Po vánoční sadě“) a třicet písem; tři další jsou postavené, ale čekají mimo katalog
(`available => false`) na vyzkoušení: ozdoba na brčko, otvírák a vložka do zásuvky podle fotky. Nehotové,
od nejbližšího:

1. **Klikátko** (`clicker`). Nepostavené, a ne z nedostatku času: zadaná klenutá destička (0,8 mm, klenba 1,5–2,5 mm
   přes Ø 25–45 mm) je při tisku naplocho převis se sklonem kolem 8° – bez podpěr se nevytiskne a s podpěrami pod
   membránou 0,8 mm nevím, jestli po jejich odtržení zbude něco, co cvaká. Než kolem toho vznikne nástroj se stránkou
   ve třech jazycích, stojí za to vytisknout jeden ručně nakreslený kus a zjistit, jestli tahle konstrukce v PLA/PETG
   cvaká vůbec. Když ano, je to rám a rotační skořepina, zhruba hodina práce.
2. **Vložka do zásuvky podle fotky** (druhý režim „organizéru podle fotky“ ze zadání): nástroj je postavený, viz
   níže, ale **mimo katalog** – ověřený je jen na kreslených fotkách. Do katalogu ho pustí až zkouška na skutečných
   fotkách skutečných věcí; pak chybí už jen texty pro SEO, ukázky a karta.
3. **Volná skladba vrstev** (`compose`, `/tools/compose`) je v katalogu i s tažením v náhledu (výběr klepnutím,
   posun, velikost, otočení) a s vlastním obrázkem jako vrstvou; karty jmenovky a klíčenky ji otevírají rovnou.
   Zápich, ozdoba a velké písmeno na ní podle zadání stát měly a nestojí: mají formuláře, které umějí víc (obrázek
   ve více barvách, jméno vepsané do písmene), a na skladbu odkazují. Při tažení se model nepřekresluje průběžně,
   až po puštění – kdyby to při zkoušení vadilo, je to místo, kde přidat.
4. **Knihovna obrázků:** cíl zadání je 100–200 siluet – je jich 178 (přibyla cukrová lebka a 40 polotovarů
   sušenek). Tvary destiček cedulky
   (`engines/shapes/`) do knihovny zařazené nejsou, žijí jen jako volba tvaru.

Co čeká na Romana (nic z toho neblokuje další práci): zkušební tisky podle §5, rozhodnutí o klikátku (bod 1),
a další nasazení. Podle zprávy koordinující session běží na
matplace.com od 8. 10. 2026 18:02 UTC `main` 9d6a49a, tedy všechno až po skladbu s tažením a vlastním obrázkem;
tři nástroje mimo katalog tam zůstávají skryté. Co je ve větvi potom (předvolby produktů ve skladbě, karty jmenovky
a klíčenky na skladbě), nasazené není.

## 8. Medaile, kolo 2: pro vítěze (18. 10. 2026)

Zadání: `docs/prompts/medaile.md` (TODO #29) a doplněk k bodu 4 (kulatý průřez článku). Větev
`feature/medallion-winners` z `main` d4f46b1.

Od Romana podle ohlasu na YouTube (video „Medaile s řetězem“, 933 zhlédnutí, nejvíc ze všech):
- medaile byla moc velká,
- článků bylo málo,
- číslo má být zlaté a hladké na podložce,
- články mají být kulaté,
- do návrhu patří 2. a 3. místo a různé tvary.

### Co se změnilo

- **Výchozí hodnoty**:
  - šířka 60 mm (rozsah 40–120),
  - 40 článků (rozsah 0–80),
  - destička 3 mm,
  - hloubka motivu 0,6 mm, tj. 3 vrstvy (pole „Hloubka motivu“ 0,4–1,0).
- **Předvolby 1., 2. a 3. místo** (`ParametricGenerator::PRESETS['medallion']`, čipy nad formulářem, stránka
  `/tools/medallion` otevírá 1. místo):
  - Předvolba nastaví číslo 1/2/3, písmo Archivo Black a barvy dílů. Dál jde všechno měnit.
  - Barva v předvolbě je seznam cívek a stránka dostane první, kterou paleta má (`ParametricGenerator::presets()`,
    používá ji `ToolsController` i `ToolSeo` pro ukázky).

  | místo | číslo | když paleta nic z toho nemá |
  |---|---|---|
  | 1. | zlatá `39_PLA_Silk_zlata_Silk_Gold` | `yellow` |
  | 2. | stříbrná `43_PLA_Silk_stribrna_Silk_Silver` | `grey` |
  | 3. | metalická marrákešská bronzová SUNLU (hledá se jménem „marrakech“ / „marrákeš“), jinak měděná `40_PLA_Silk_medena_Silk_Copper` | `orange` |
  | deska | `01_PLA+_cerny`, `44_c_MATTE_PLA+_BLACK`, cokoli s „black“ ve jménu | `black` |

  Marrákešská bronzová v katalogu (`database/data/farm_filaments.json`) zatím není, proto dnes vychází měděná. Jakmile
  ji správa farmy přidá s „Marrakech“ v názvu, 3. místo ji vezme samo.
- **Líc dolů** (rodina `shape`, `face_down` v `shape_kinds.build` jen pro `medallion`):
  - Motiv leží ve spodních vrstvách, vlastní díl `color_<n>` vedle desky (deska má v těch vrstvách kapsu).
  - Číslo, jméno i obrázek jsou zrcadlené zleva doprava, takže po otočení čtou správně (test: těžiště písmene L leží
    vpravo).
  - V prvních vrstvách jsou dvě barvy vedle sebe: `multi_material`, žádná `color_changes`.
  - Nad motivem je už jen deska, očko a řetěz v barvě těla.
  - Nahoře na rubu je lem 2 mm široký a 0,8 mm vysoký, ve stejné barvě.
  - Očko je vždy nahoře na ose (pole „poloha očka“ medaile už nemá).
  - Náhled a ukázky (`view=use`) ukazují medaili otočenou lícem nahoru: `parts["use"]` je tisk otočený kolem osy Y.
- **Tisk po dílech**:
  - Medaile je nově v `OrderService::ASSEMBLED` (jediná změna ve farmě, samostatný commit, se souhlasem řídící
    session).
  - Objednávka tedy startuje `by_parts`: deska z tmavé cívky, číslo ze zlaté. Test `ToolsFlowTest` to ověřuje.
  - Bez toho by se `body` a `color_1` slily a tisklo by se jednou barvou.
- **Články s kulatým průřezem** (`_link`, `_link_profile`):
  - Průřez má ⌀ 4 mm, dole plošku 1 mm a od plošky šikmý náběh 45° od svislice až k tečně kružnice.
  - Výška článku je 4,33 mm. Ovál 30 × 18 mm zůstal.
  - Mezera je o 0,4 mm užší než průřez, zacvaknutí se nemění.
  - Článek je postavený rotací profilu o 180° kolem obou konců a vytažením profilu podél rovných stran. Má 3 650
    trojúhelníků.
  - Krokování po vrstvách mělo 16 tisíc trojúhelníků na článek; 40 článků pak bylo přes limit kreslení (650 tisíc).
- **Filament řetězu**: jeden článek má 838 mm³, předtím (hranatý 4 × 4 mm, výška destičky 4 mm) asi 1 030 mm³. Na 40
  článků je to 33,5 cm³ místo 41,2 cm³, tedy o 7,7 cm³ (asi 9,5 g plného PLA) **méně**.
- **Úhel**: 45° od svislice je 45° od vodorovné. Orca v profilu farmy dává podpěry pod 30° od vodorovné
  (`support_threshold_angle` 30), rezerva je tedy 15°.
- **Podložka 220 × 220 mm**:
  - Články leží vedle medaile a nad ní, nejvýš 6 v řadě.
  - Medaile 60 mm se 40 články zabere 195 × 176 mm.
  - Medaile 120 mm se 40 články zabere 220 × 215 mm.
  - Víc článků, než se vejde, se vytiskne jen do počtu, který se vejde, s varováním `links_cut` (při 80 požadovaných
    je to 54). V notes je pak `chain.asked`.
  - Druhá podložka jen s články by znamenala nový druh výrobku. Neudělal jsem ji.
- **Sedm tvarů**:
  - kruh, hvězda a šestiúhelník jako dřív,
  - nově osmiúhelník (plochý nahoře, 60 mm přes plochy), štít (rovný vršek, rovné boky do půlky a oblouky do
    špičky), rozeta (kruh s 18 vroubky) a srdce,
  - Motiv u štítu a srdce sedí ve středu největšího vepsaného kruhu (`_roomiest`).
- **Texty**:
  - V cs/en/es se změnily titulek a hint karty („Medaile pro vítěze: 1., 2. a 3. místo, s řetězem, tiskneme ve
    zlaté, stříbrné a bronzové“), klíčová slova (vítěz, závody, turnaj, škola, oslava, dětský den…), lead a tip
    stránky a stránka pro vyhledávače (`lang/*/tools_seo/medallion.php`).
  - Nové klíče jsou v `lang/src/medallion2.json`: předvolby, tvary, „Hloubka motivu“ a varování `links_cut`.
- **Ukázky** (`public/img/tool-examples/medallion-{1,2,3}.png`, `matplace:tool-examples medallion --force`, bez
  `--card`):
  1. kruh se zlatou jedničkou,
  2. štít se stříbrnou dvojkou,
  3. rozeta s bronzovou (měděnou) trojkou,
  vše po 40 článcích.
- **Karta** (`public/img/tools/medallion-800.jpg`) je studiová fotka ze session E. Nepřepsal jsem ji renderem. Nová
  karta (zlatá jednička s řetězem) chce novou studiovou fotku, předlohou je ukázka 1.

### Ověřeno

- **Engine** (`ShapeToolsTest`):
  - výchozí 60/40,
  - motiv jako vlastní díl ve vrstvách 0–0,6 (i 0–1,0 při hloubce 1),
  - zrcadlení,
  - očko na ose, lem,
  - objem článků,
  - sedm tvarů na Z = 0,
  - 220 × 220 i pro 120 mm a pro 80 článků,
  - obrázek v barvách také lícem dolů.
- **Stránka** (`ToolPageTest`): předvolby bez farmy i s katalogem farmy, texty v cs/en/es. Úvodní stav ani žádná
  předvolba nevarují.
- **Farma** (`ToolsFlowTest`): objednávka startuje po dílech.
- **Lokální řez**:
  - Kde: AnycubicSlicerNext 2.0 (fork Orcy), profily farmy `machine.json` (Kobra S1, tryska 0,4),
    `process_standard.json` se zapnutými podpěrami `tree(auto)` a prahem 30°, `filament_pla.json`.
  - Výsledek pro 60 mm „1“ se 40 články: žádná podpěra (v G-kódu není `;TYPE:Support`), 38,6 g, 1 h 26 min,
    22 vrstev.

### Co ověří až tisk

- Jestli články zacvaknou a nepraskají: přesah 0,4 mm, nově na kulatém průřezu.
- Jestli je líc s číslem hladký a barvy vedle sebe se nepřetírají: číslo v první vrstvě musí tiskárna tisknout druhou
  tryskou nebo z druhé cívky (Kobra S1 s ACE, Kobra X).
- Jestli ploška 1 mm drží článek na podložce, nebo se kraj první vrstvy zvedá.

### 8a. Lícem nahoru, změna po výšce (19. 10. 2026)

**Proč**: farma tiskne „po dílech“ každý díl na samostatné podložce (`PrepareFarmOrder`: `part-1.stl`,
`part-2.stl`). Dva filamenty v jedné podložce zatím neumí, `multi_material` se ve farmě nikde nečte. Medaile lícem
dolů by tedy vyšla jako dvě věci: černá deska s prázdnou kapsou 0,6 mm a samostatná zlatá jednička 0,6 mm. Řídící
session rozhodla:
- teď medaile lícem nahoru se změnou po výšce,
- tisk dvou filamentů v jedné podložce je nová práce farmy.

**Jak je to teď**:
- **Číslo nebo obrázek** vystupuje nad desku o `relief` (výchozí 0,6). Barvy obrázku se mění po výšce jako
  v kole 1, jednička je jedna výměna.
- **Lem 2 mm** kolem medaile je součástí prvního dílu motivu (`color_1`): je v jeho barvě a jeden krok vysoký, takže
  každé pásmo vrstev drží jeden filament.
- **Deska 4,4 mm**, stejně jako článek (4,33 mm zaokrouhleno na vrstvy). Výměna filamentu po výšce barví celou
  podložku, i řetěz; články proto musí končit pod výměnou. S články a tenčí deskou ji nástroj zvedne na 4,4 mm
  (`notes.thickened`). Bez článků zůstane, jak je zadaná.
- **Zrcadlení**: žádné.
- **Očko** zůstává nahoře na ose.
- **Předvolby, tvary, 60 mm / 40 článků a kulaté články** zůstávají beze změny.
- **Farma**: `medallion` už není v `OrderService::ASSEMBLED`. Objednávka je jedna podložka: deska z tmavé cívky,
  výměna na zlatou ve 4,4 mm (`ToolsFlowTest`).

**Varianta lícem dolů** je v enginu dál, za volbou `inlay` (a `depth`). Stránka ji nenabízí, `clean()` ji z formuláře
nepustí. Test `test_a_medal_face_down_with_its_motif_inlaid_waits_in_the_engine` ji staví přímo přes
`param_tool.py`. Zapnout ji jde, až farma vytiskne dva filamenty v jedné podložce:
1. přidat `inlay` do FLAGS a `depth` do FIELDS medaile,
2. vrátit `medallion` do ASSEMBLED, nebo nový druh tisku.

**Ukázky** jsou překreslené lícem nahoru. Karta zůstává studiovou fotkou.

### 8b. Kolo 3: zarovnaný motiv, velikost motivu, lem, nové barvy (19. 10. 2026)

Zadání: `docs/prompts/medaile-kolo3.md` (TODO #32). Od 19. 10. farma umí jednu podložku se dvěma až čtyřmi
filamenty (TODO #31, AL.md §10), takže lícem dolů jde tisknout.

- **Volba `motif`** (první volba stránky, `ParametricGenerator::FIRST`):
  - **`flush`, zarovnaný** (výchozí): lícem dolů, motiv a lem jsou ve spodních 0,6 mm jako díl `color_1` vedle
    desky, zrcadlený. Návrh nese `multi_material: true` a `one_plate_required: true` (v `tool_params`, zapisuje
    `ParametricGenerator` z notes).
  - **`raised`, vystouplý**: kolo 2b (lícem nahoru, změna po výšce, deska aspoň 4,4 mm kvůli článkům).
  - Bývalá volba `inlay` v enginu zůstává jako alias pro `flush`.
- **Velikost motivu** (`motif_size`, 20–95 % šířky, výchozí 55 %):
  - u textu je to úhlopříčka bloku textu, u obrázku průměr kruhu, do kterého se vejde;
  - nikdy přes vnitřní okraj (`frame`);
  - jednička na 60 mm má 19,8 × 26,4 mm, dřív vyplnila kruh až po okraj 2 mm.
- **Lem** (`border`, výchozí zapnutý, je ve `FLAGS_ON`): 2 mm podél obrysu medaile, mimo očko, vždy v první barvě
  motivu. Zarovnaný ve spodních vrstvách, vystouplý jeden krok nad deskou. Lem na rubu z kola 2 je pryč.
- **Výchozí barvy předvoleb**:
  - medaile a řetěz `body`: zlatá 39, stříbrná 43, bronzová (marrákešská podle jména, jinak měděná 40);
  - číslo a lem `color_1`: červená Silk `44_PLA_Silk_cervena_Silk_Red`, jinak `05_PLA+_cerveny`, bez farmy `red`.
  - Medaile otvírá 1. místo, má výchozí text „1“ a nemá ukázkový obrázek: s předvolbou se stejně neukazoval, a test
    stavu stránky by jinak stavěl hvězdičku na 55 % a hlásil tenké čáry.
- **Farma** (session 2, větev `feature/one-plate-required`):
  - `designParts` dává díly návrhu s `one_plate_required` bez ohledu na ASSEMBLED,
  - `by_parts` je zapnuté od začátku,
  - když jedna podložka nejde, zakázka skončí chybou `one_plate_needed`.
  - Medaile v ASSEMBLED není: vystouplá se po dílech tisknout nesmí.
- **Stránka**:
  - volba „Motiv“ s vysvětlením,
  - posuvník „Velikost motivu“ v %,
  - zaškrtávátko „Lem“,
  - texty v cs/en/es (`lang/src/medallion3.json`), lead, tip a stránka pro vyhledávače přepsané.
- **Testy**:
  - `ShapeToolsTest` zarovnaná medaile: výchozí stav, díl v 0–0,6, lem v dílu motivu, 55 % i 80 %, zrcadlení,
    7 tvarů, obrázek, 220 × 220, neplatný `motif` 422;
  - `ShapeToolsTest` vystouplá medaile: změna ve 4,4, nezrcadlená, zesílení desky;
  - `ToolPageTest`: předvolby bez farmy i s katalogem, texty ve třech jazycích;
  - `ToolsFlowTest`: zarovnaná nese příznaky, vystouplá jde na farmu jako jedna podložka se změnou.
- **Ukázky** jsou překreslené:
  1. zlatá kulatá medaile s červenou jedničkou a lemem,
  2. stříbrný štít s červenou dvojkou,
  3. bronzová (měděná) rozeta s červenou trojkou,
  vše po 40 článcích.
  Karta zůstává studiovou fotkou. Nová fotka podle ukázky 1 je pro session E nebo Romana.

**Hloubka motivu a výměny filamentu (upřesnění od Romana 19. 10.)**:
- Motiv a lem jsou jen ve spodních vrstvách. V těchto vrstvách je vedle nich placka v druhé barvě. Nad nimi je už jen
  placka, očko a řetěz jednou barvou, bez výměn. Řetěz i očko jsou celé v barvě placky.
- Pole **„Hloubka motivu“** (`depth`, 0,4–1,0 mm, výchozí 0,6) se ukazuje jen u zarovnaného motivu, jako posuvník
  mezi hlavními poli. Pod ním je odhad výměn z řezu. Nápověda u číselného pole (`param.<tool>.<field>.hint`) se nově
  vypisuje i v `tools/_num.blade.php`.
- **Řez**:
  - Nástroj: AnycubicSlicerNext 2.0.0.3 CLI, tak, jak řeže farma jednu podložku (AL.md §10).
  - Vstup: 3MF s objektem na díl (`ThreeMfWriter`, `body` filament 1, `color_1` filament 2), `machine.json`,
    `process_standard.json` + `PrepareFarmOrder::ONE_PLATE_PROCESS` (čisticí věž 25 mm), 2× `filament_pla.json`.
  - Model: výchozí medaile 60 mm, „1“, lem, 40 článků.

| hloubka motivu | vrstvy | `total filament change` | filament (placka, motiv) | čas |
|---|---|---|---|---|
| 0,4 mm | 2 | **2** | 39,54 g + 0,86 g | 1 h 36 min |
| 0,6 mm (výchozí) | 3 | **4** | 39,95 g + 1,40 g | 1 h 42 min |
| 0,8 mm | 4 | **4** | 39,94 g + 1,56 g | 1 h 42 min |
| 1,0 mm | 5 | **6** | 40,24 g + 2,19 g | 1 h 48 min |

Slicer střídá pořadí barev po vrstvách, takže sudý počet vrstev nestojí výměnu navíc (2·⌈n/2⌉). V G-kódu není
`;TYPE:Support`. Pro srovnání: tatáž medaile jednou barvou (vystouplá bez výměn) má 38,6 g a 1 h 26 min. Výměny a věž
tedy stojí asi 16 minut a 1,4 g.

### 8c. Kolo 4: zaoblené hrany medaile, kulaté konce článků, menší mezera (20. 10. 2026)

Zadání: `docs/prompts/medaile-kolo4.md` (TODO #33), po prvním dvoubarevném výtisku F26‑000089 na Kobře X.

- **Zaoblený obrys medaile** (`_soft_plate`, `MEDAL_ROUND = 1.0`), u obou motivů:
  - Nahoře plná čtvrtkružnice 1 mm.
  - Dole, kde leží líc (u vystouplého motivu rub), zaoblení 1 mm jako u článků: kruh jen tam, kde se nevyklání víc
    než 45° od svislice, pod ním rovný sklon 45° k podložce. Líc tak začíná 0,59 mm od obrysu.
  - Model je ve vrstvičkách po 0,1 mm (polovina vrstvy), ve slicu jsou schody neviditelné.
  - Zaoblená je jen vnější hrana placky (kruh, hvězda, štít…). Očko i jeho otvor se zaoblí stejně, zadarmo, protože
    jde o tentýž obrys.
  - Lem a motiv: u zarovnaného motivu zůstává líc plochý v rovině podložky. Vnější hrana lemu dostane zaoblení
    placky, takže kraj je ve spodních 0,6 mm v barvě lemu, nad ním v barvě placky. U vystouplého motivu stojí lem
    i motiv na ploše vršku, uvnitř zaoblení: lem je pořád 2 mm, jen o 1 mm dál od kraje (58 mm napříč).
- **Kulaté konce článků**: konec mezery je profil článku otočený kolem osy konce, tedy půlkoule ⌀ 4 nahoře a stejné
  zkosení 45° s ploškou 1 mm dole. Bez podpěr.
- **Menší mezera**: `LINK = (30, 18, 4, 1.6)`, čtvrté číslo je nově vzdálenost špiček kulatých konců. Dřív byla mezera
  3,6 mm mezi rovnými konci, teď jsou špičky od sebe 1,6 mm, tedy o 2 mm méně. Výpočet zacvaknutí:
  - Sousední příčka ⌀ 4 projde, když se článek ve své rovině rozevře o 4 − 1,6 = **2,4 mm** (přesah).
  - Článek jako zakřivený nosník (střednice: rovné strany 12 mm ve vzdálenosti 14 mm, oblouky R 7), dvě síly na
    špičkách mezery: ∫y²ds = 5 585 mm³, I = π·4⁴/64 = 12,6 mm⁴.
  - Síla F = δ·E·I / ∫y²ds ≈ 2,4 · 3 500 · 12,6 / 5 585 ≈ **19 N** (asi 2 kg v prstech).
  - Nejvíc namáhaná je protější strana (rameno 14 mm): poměrné prodloužení ε = 14 · 2 · 2,4 / 5 585 ≈ **1,2 %**. PLA
    pruží asi do 2–3 %, takže článek se rozevře a vrátí. Nepovolí sám od sebe: tah řetězu medaili (40 g) je
    o dva řády menší než 19 N.
  - Kdyby to bylo moc tuhé nebo moc volné, mění se jediné číslo `LINK[3]` (1,6). Notes nesou `chain.tips`.
  - Objem článku 845,9 mm³ (dřív 838,3), 4 398 trojúhelníků.
- **Díly v jednom rámu** (`parts["_shared"]`, `param_tool.py`; oprava chyby, která je v produkci):
  - Dosud `param_tool.py` posunul každý díl do jeho vlastního rohu. Farma (`PrepareFarmOrder::prepareOnePlate`)
    i náhled zakázky ale skládají díly podle jejich souřadnic.
  - U medaile s lemem to sedělo jen náhodou: lem začínal v rohu placky. Bez lemu (`border` vypnutý) dostala farma
    číslo v rohu placky (0, 0) místo na (20, 17), ověřeno proti `main`.
  - Se zaobleným lemem by byl lem posunutý o 0,06 mm.
  - Teď díl medaile lícem dolů leží tam, kde ho má celá medaile. Platí jen pro díly s `_shared` (dnes zarovnaná
    medaile). Velikost dílu v `bbox` zůstává jeho vlastní.
- **Ukázky** jsou překreslené (`matplace:tool-examples medallion --force`), protože je vidět zaoblení i kulaté konce.
- **Testy** (`ShapeToolsTest`):
  - šířka líce na podložce 60 − 2 · 0,536 a rubu 60 − 2 · 0,688,
  - lem zaoblený s plackou,
  - díl lemu v rámu medaile,
  - `chain.tips`, objem článků,
  - vystouplý lem 58 mm na ploše vršku.

**Řez** (AnycubicSlicerNext 2.0.0.3 CLI; profily farmy: `machine.json`, `process_standard.json`, `filament_pla.json`).
Model: výchozí medaile 60 mm, „1“, lem, 40 článků.

| co | podpěry | filament | čas |
|---|---|---|---|
| jedna podložka, dva filamenty (3MF po dílech + `ONE_PLATE_PROCESS`), hloubka 0,6 | vypnuté jako na farmě | 40,10 g + 1,37 g, `total filament change` = 4 | 1 h 43 min |
| totéž v kole 3 | vypnuté | 39,95 g + 1,40 g, 4 výměny | 1 h 42 min |
| celá medaile jednou barvou | **zapnuté** (`tree(auto)`, práh 30°) | 39,40 g | 1 h 27 min |

S povolenými podpěrami slicer žádnou nepostavil: v G-kódu není `;TYPE:Support` ani `;TYPE:Overhang wall`, 22 vrstev.
Dvoubarevnou podložku se zapnutými podpěrami Orca neřeže vůbec. Hlásí konflikt drah mezi díly, a to i u kola 3, takže
tak se řez dělat nedá. Farma podpěry nezapíná.

**Co ověří až tisk**: jestli jde článek s přesahem 2,4 mm zacvaknout rukou bez prasknutí. Jestli ne, stačí změnit
`LINK[3]` (třeba na 2,0). Dál jestli spodní zaoblení 45° nechá na líci čistý kraj lemu.

### 8d. Kolo 5: plochý vršek článku, mezera 0,4 mm, žehlení vršku placky (22. 10. 2026)

Zadání: doplněk z 22. 10. v `docs/prompts/medaile-kolo4.md` (TODO #34), po Romanově výtisku článku kola 4. Na fotu
jsou švy na vršku: horní vrstvy kruhového profilu jsou tenké proužky, které se špatně přilepují.

- **Profil článku je souměrný podle osy** (`_link_profile`):
  - dole i nahoře ploška stejně široká, k ní sklon 45° k místu, kde ho kruh ⌀ 4 tečně přebírá;
  - pod osou i nad ní stejný počet vrstev;
  - kulaté konce mezery jsou tentýž profil otočený kolem osy konce, takže mají vršek na výšce plošky.
- **Výška článku 4,0 mm** (`LINK_HEIGHT`): 20 vrstev po 0,2, 10 pod osou a 10 nad ní, plošky 1,66 mm. Proč ne 4,4 mm
  (22 vrstev, plošky 1,26 mm, blíž zadaným „~1 mm“):
  - Žehlení `topmost` žehlí nejvyšší vrstvu každého objektu.
  - Při výšce 4,4 mm jsou vršky 40 článků ve stejné vrstvě jako vršek placky a žehlí se taky: 39,5 m drah navíc,
    **+23 min**.
  - Při výšce 4,0 mm se žehlí jen placka: 18,6 m drah, **+12 min**.
  - Vystouplá medaile se teď s články zesiluje na 4,0 mm místo 4,4 mm (`notes.thickened`).
  - Kdyby Roman chtěl užší plošky, je to jediné číslo `LINK_HEIGHT = 4.4`, za cenu žehlení článků.
- **Mezera 0,4 mm** (`LINK = (30, 18, 4, 0.4)`), o 1,2 mm méně než v kole 4:
  - Přesah: příčka ⌀ 4 projde, když se článek ve své rovině rozevře o 4 − 0,4 = **3,6 mm**.
  - Stejný model jako v §8c: ∫y²ds = 5 585 mm³ a I profilu ve směru rozevření 12,8 mm⁴ (spočteno z profilu).
  - Síla F = 3,6 · 3 500 · 12,8 / 5 585 ≈ **29 N** (asi 3 kg v prstech; kolo 4: 19 N).
  - Prodloužení na protější straně ε = 14 · 2 · 3,6 / 5 585 ≈ **1,8 %** (kolo 4: 1,2 %).
  - PLA pruží asi do 2–3 %, rezerva je menší než v kole 4. Kdyby článek při zacvaknutí praskal na protější straně,
    vrátit `LINK[3]` na 0,8 (1,6 %, 26 N).
  - Mezi špičkami při slicování zůstává 0,4 mm, tedy šířka jedné dráhy. Obrysy obou konců jsou od sebe 0,8 mm
    (středy drah), takže se neslijí. Na první vrstvě je mezera mnohem větší (plošky konců mají ⌀ 1,66).
  - Objem článku 852,5 mm³, 4 984 trojúhelníků.
- **Žehlení horní plochy** (zaškrtávátko `ironing` u medaile, výchozí zapnuté, `FLAGS_ON`):
  - Návrh nese `tool_params.process = {ironing_type: topmost}`, zapisuje ho `ParametricGenerator::create`. Farma
    a kalkulace ho převezmou do přepisů procesu (session 2, `feature/design-process-hints`).
  - Průtok, rychlost a rozteč žehlení zůstávají z profilu farmy (10 %, 30 mm/s, 0,15 mm).
  - Z formuláře `process` projít nejde: `clean()` zná jen svoje klíče (test).
  - Vypnuté zaškrtávátko: v návrhu žádný `process`.
  - Nápověda v cs/en/es (`lang/src/medallion5.json`) říká „asi 12 minut u medaile 60 mm“, ne jen „několik minut“.
  - Platí pro obě varianty motivu. U vystouplé medaile je nejvyšší plochou vršek čísla a lemu.
- **Ukázky** jsou překreslené (nižší článek s ploškou nahoře).
- **Testy**:
  - `ShapeToolsTest`: profil (4,0 / 1,66 / 45°), `tips` 0,4, objem článků, zesílení vystouplé na 4,0, zaškrtávátko
    na stránce;
  - `ToolsFlowTest`: `process` u zarovnané i vystouplé medaile, bez `process` při vypnutém, `process` z formuláře
    neprojde.

**Řez** (AnycubicSlicerNext 2.0.0.3 CLI, profily farmy). Model: výchozí medaile 60 mm, „1“, lem, 40 článků, jedna
podložka, dva filamenty.

| varianta | filament | výměny | čas |
|---|---|---|---|
| kolo 5, bez žehlení | 41,01 g + 1,37 g | 4 | 1 h 44 min |
| kolo 5, `ironing_type = topmost` | 41,08 g + 1,38 g | 4 | **1 h 56 min** |
| zkouška: článek 4,4 mm, se žehlením | 42,92 g + 1,38 g | 4 | 2 h 13 min |
| celá medaile jednou barvou, podpěry **povolené** | 40,31 g | – | 1 h 29 min |

S povolenými podpěrami nevznikla žádná podpěra ani převislá stěna (`;TYPE:Support` ani `;TYPE:Overhang wall`).

Kde se žehlí (součet drah `;TYPE:Ironing` podle výšky, kolo 5):
- **4,4 mm, vršek placky**: 18,6 m, asi 10 min.
- **0,6 mm, vršek dílu čísla a lemu**: 3,7 m, asi 2 min. Je to samostatný objekt, takže `topmost` žehlí i jeho
  vršek, i když ho pak zakryje placka. Ušetřit to jde jen žehlením po objektech (nastavení objektu v 3MF), a to je
  práce farmy (session 2).

**Co ověří až tisk**:
- jestli vršek článku s ploškou drží,
- jestli jde článek s přesahem 3,6 mm zacvaknout rukou bez prasknutí,
- jak vypadá žehlený rub medaile.

### 8e. Poutko na stužku (1. 11. 2026, session 3, TODO #59)

Zadání `docs/prompts/medaile-poutko.md`, větev `feature/medal-ribbon`. Roman: „pro medaili by to chtělo i poutko na stužku, ne
jen očko na řetěz; šíře by měla být volitelná“ (`docs/img/zadani-medaile-poutko.png`).

- Volba `hang` hned za `motif` (`FIRST` je teď seznam): `chain` = očko a řetěz, výchozí, model se nemění (objem a rozměry v testu
  proti číslům před změnou), `ribbon` = poutko. Předvolby `hang` nenastavují: kdo zvolí stužku a klikne na „2. místo“, zůstane
  na stužce; uložené návrhy bez `hang` zůstávají s řetězem. Čtvrtou předvolbu jsem nepřidal, není potřeba.
- Poutko (`_ribbon_loop` v `shape_kinds.py`): štěrbina `ribbon_w` + 1 × 3 mm, rohy zaoblené 0,8 mm, příčka 3 mm, jazýček o 4 mm
  širší na každé straně, horní rohy 2 mm. Štěrbina začíná 1,5 mm nad obrysem. Ramena: hull spodní hrany jazýčku s pásem uvnitř
  obrysu, o 3 mm širším na každé straně, kde na to medaile stačí (nejhlouběji 12 mm). Pole `ribbon_w` 10 až 40 mm, výchozí 20,
  jen u stužky; `eye_hole`, `eye_wall` a `links` jen u řetězu. `notes.ribbon` = `{w, slot, bar, tab, x, y}`.
- **Odchylka od zadání:** štěrbina stojí nad nejvyšším bodem obrysu **v celé šířce jazýčku**, ne jen na ose. U srdce je na ose
  zářez a boule po stranách jsou výš; podle osy by štěrbina prořízla boule s motivem a lemem. Jinak to vychází stejně (kruh,
  šestiúhelník, štít, osmiúhelník, rozeta, hvězda). Rameno u srdce sahá pod zářez, aby nezbylo okénko. Štěrbina se i tak odečítá
  z vrstev i lemu.
- Hvězda: špička je užší než jazýček v každé hloubce, ramena se do ní zužují (nálevka). Nejširší stužka na nejmenší medaili:
  jazýček 49 mm přesahuje medaili 40 mm, model je platný, žádné varování nepřidávám.
- Název dílu `body`: **neutrální „Medaile“ (en Medal, es Medalla) pro obě varianty.** Menší zásah: jeden text, `parts.ts` ani
  `OrderService::partLabel` se nemění. Název podle parametrů by znamenal předat parametry do `partLabel` na všech místech volání
  (stránka nástroje, panel kalkulace, objednávka). Navíc „Medaile a řetěz“ bylo nepravdivé už u `links = 0`. Že je řetěz v tomtéž
  dílu, říká tip a údaj o článcích na stránce.
- Chipy: `ParametricGenerator::CHOICE_ICONS` (`body` → `SHAPE_ICONS`, `hang` → `chain`, `ribbon`), `tools/_choice.blade.php` obecně,
  ikony `i-hang-*` za `i-shape-*`. Text v `title`, `aria-label` i pod ikonou.
- Texty `lang/src/medal_ribbon.json`; `lead`, `tip`, `title`, `hint` medaile zmizely ze skupin `lang/*/param.php` a `tools.php`,
  JSON má přednost a druhá kopie by zastarala. Název nástroje se změnil, proto i `heading` v `lang/*/tools_seo/medallion.php`;
  zbytek stránky pro vyhledávače jsem neměnil.
- Ověřeno: testy `ShapeToolsTest` (štěrbina prázdná v celé tloušťce lícem dolů i nahoru, stěny a příčka, jazýček 34 mm, sedm tvarů
  jedno těleso), `ToolPageTest`. Chrome lokálně cs a es na 1280 a 390 px: `--flows=medal-ribbon`, `medal-chips` (chipy, co ukazují a skrývají, bez vodorovného posuvu; „2. místo“ nechá stužku); en jen testem.
- **Ověří až tisk:** příčka 3 × 4,4 mm drží tah za stužku; štěrbina 3 mm stačí pro stužku 1 mm; rohy jazýčku a štěrbiny po zaoblení
  hran medaile (na vrchu při tisku je štěrbina o 2 mm vyšší a příčka tam má jen 1 mm).
- Snímky `docs/img/medal-ribbon.png`, `medal-ribbon-chips-1280.png`, `medal-ribbon-chips-390.png`.

## 9. Brčko: text podél, klipy po délce, průměr (29. 10. 2026, session G)

Zadání `docs/prompts/brcko-text-podel.md` (TODO #55), větev `feature/straw-along`. Roman u `/tools/straw-topper`:
když se místo obrázku zadá jméno, chce volbu orientace; startovací návrh podél brčka tak, aby se ho dotýkal a držel;
průměr brčka nenašel.

### Co se změnilo

- **Volba „Ozdoba na brčku“: Napříč / Podél brčka** (`text_dir` = `across` | `along`, v `CHOICES['straw']`).
  Napříč je dnešní stav a první hodnota, takže návrh uložený před touto volbou se otevře, jak byl.
  Volba je vidět i u obrázku: stránka nemá podmínku „je zadaný text“ a podél brčka dává smysl i obrázku (viz níž).
- **Podél brčka se jméno otočí o čtvrt otáčky doleva** (`shape_kinds.build`, větev `is_text`). Čte se zdola nahoru,
  od sklenice k puse, jako hřbet knihy v češtině a španělštině. Hlavní důvod je ale tvar: k brčku vpravo přiléhá
  účaří, nejrovnější hrana slova (písmena na něm stojí, nahoře se střídají vysoká a nízká). Ozdoba se tak brčka
  dotýká po celé délce jména. Obrázek se neotáčí, má svůj vlastní „nahoře“.
- **Klip po délce, ne dva klipy**: podél brčka stojí klip vpravo a běží tak daleko, kam destička sahá do 4 mm od
  brčka (pás pod klipem, `tab`), nejméně 14 mm (`CLIP_MIN`). U jména je to celá jeho délka (Ela 40 mm → klip 40 mm),
  u kulaté destičky jen oblouk (35 mm kruh → klip 24 mm). Profil je stejný jako dosud: vůle 0,4 mm, stěna 1,6 mm,
  otevřený nahoře na 60 % průměru, zapuštěný 0,5 mm do podložky. Proč jeden dlouhý:
  - destička je s trubkou spojená po celé délce, ne krkem 14 mm, takže se na brčku nepootočí ani neohne;
  - pás pod klipem spojí i písmena, která se nedotýkají (Ela bez něj potřebovala můstky a stránka hlásila „spojili
    jsme je můstkem“). Podél brčka se proto můstky dělají až po pásu a jen pro to, co zůstane volné;
  - převis je stejný jako u krátkého klipu, delší trubka ho nezhorší;
  - brčko se dá do dlouhého klipu i nasunout z konce, ne jen zacvaknout.

  Úchyt polohy klipu (`eye_pos`) se podél brčka schová (`WHEN`): klip je tam, kde je brčko. Model proto neposílá
  `outline` a náhled úchyt neukazuje. `notes.clip` = `{length, along}` říká délku klipu.
- **Průměr brčka nahoře**: v první části hned pod jménem chipy **Jiný průměr · 6 mm tenké · 8 mm běžné · 12 mm
  bubble tea** (`straw_size`, zapisují `straw_d` přes `FILLS` jako magnety), pod nimi posuvník 5–14 mm s nápovědou
  „Vnější průměr, změřte ho posuvkou nebo pravítkem.“ Ručně zadané číslo vrátí chip na „Jiný průměr“. V Rozměrech
  pole už není. `param.blade.php`: pole, které píše volba první části, stojí pod ní (`$filledBy`), jinak by mezi
  chipy a posuvníkem bylo jméno.
- **Výchozí návrh** `PRESETS['straw']['ela']` a `->defaults('preset', 'ela')` na route: „Ela“ podél brčka, 8 mm,
  šířka 40 mm, tloušťka 3, okraj 1,5, písmena vystouplá. Barvy: destička červené PLA+ (`05_PLA+_cerveny`, jinak
  jakákoli červená cívka, bez farmy vestavěná červená), písmena bílé PLA+ (`02_PLA+_bily`). Otevře se bez upozornění.
- Texty: `lang/src/straw_along.json`. Tip stránky říká vnější průměr a vůli 0,4 mm. Pole šířky se jmenuje „Velikost
  ozdoby“ s nápovědou „Délka jména, u obrázku jeho šířka.“ Staré `straw.tip` a `f.straw.width` jsou z
  `lang/*/param.php` pryč, aby text nebyl na dvou místech.

![Výchozí návrh: Ela podél brčka, klip po celé délce](img/straw-along.png)
![Telefon: chipy brčka, průměr, směr](img/straw-along-390.png)

### Ověřeno

- `HeldShapesTest` (5 testů): `test_a_name_along_the_straw_is_held_by_a_clip_along_it`:
  - napříč klip 14 mm s `outline`;
  - podél model delší v ose brčka a užší napříč, klip dlouhý jako model, bez `outline`;
  - stejná výška klipu, bez `pieces_tied`;
  - kruh podél: klip mezi 14 a 35 mm.

  `test_the_page_opens_with_a_name_along_a_common_straw_and_asks_for_the_straw_first`:
  - předvolba na stránce;
  - pořadí jméno → chipy → průměr → rozměry, pole jen jednou;
  - `eye_pos` jen napříč;
  - `clean()` s `s12` dá 12 mm, bez volby `across`.
- `ToolPageTest` (předvolba `ela` se staví bez upozornění), `ParametricToolsTest`, `ToolVisibilityTest`: 43 testů
  zelené. pint, tsc, build.
- Stránka lokálně jako admin (1280 a 390 px):
  - otevře se s Ela podél, 8 mm, úchyt klipu schovaný, bez upozornění a bez vodorovného posunu;
  - chip 12 mm zapíše 12;
  - Napříč ukáže polohu klipu.
- **Řez** (AnycubicSlicerNext 2.0.0.3 CLI, `machine.json` + `process_standard.json` + `filament_pla.json`, orientačně):
  Ela podél, 8 mm: **4,0 g, 12 min**. Bez podpěr a slicer neoznačil žádnou převislou stěnu (`;TYPE:Overhang wall` 0,
  `;TYPE:Support` 0, 3 vnitřní mosty).

### Co čeká na tisk (Roman)

Zkušební kalkulace: po nasazení otevřít jako admin `https://matplace.com/tools/straw-topper` (otevře se výchozí
návrh), **Spočítat cenu a možnosti tisku**. Odkaz `/c/…` vznikne až na produkci, místně ho nejde udělat.
Při zkoušce sledovat:

1. Jestli brčko 8 mm do klipu zacvakne shora bez prasknutí okrajů, nebo jde jen nasunout z konce. Po délce 40 mm je
   zacvaknutí tužší než u 14 mm.
2. Jestli ozdoba na brčku drží a neotáčí se kolem něj, ani když se brčkem míchá.
3. Horní okraje trubky (převis bez podpěr): hladké, nebo s převislými vlákny. Uvnitř nesmí zůstat nic, co brčko
   odírá.
4. Vůle 0,4 mm: jde ozdoba posunout po brčku nahoru a dolů, ale sama nesjede?
5. Jestli se jméno čte zdola nahoru dobře, nebo by bylo lepší obráceně (shora dolů je jedna změna znaménka
   v `art.rotate(90)`).
6. Nástroj zůstává mimo katalog (`available => false`), dokud tohle neprojde.

**Známé drobnosti**:
- Táhlo šířky v náhledu leží na ose x. Podél brčka šířka znamená délku jména (osa y), takže tah táhlem změní ozdobu
  v jiném směru, než se táhne. Velikost se mění úměrně, takže nic neselže.
- Volba Napříč / Podél se ukazuje i u obrázku, protože stránka neumí podmínku „je zadaný text“.

### 9a. Kolo 2: prázdná trubka, klip 15 mm (30. 10. 2026, session G)

Roman po první kalkulaci (straw-36x40x11.stl, 3 g, 12 min, červená a bílá PLA+ sedí), větev `fix/straw-clip`:

- **„Vstupuje hrana do prostoru brčka“**: pás destičky pod klipem (`tab` v `_clip`) byl tlustý jako destička (3 mm)
  a sahal až k vnějšímu okraji trubky, takže vystoupil 1,8 mm nad dno otvoru, kudy jde brčko. Chyba byla i u klipu
  napříč. Teď `_clip` vrací i prostor brčka (válec o poloměru průměr/2 + 0,2 mm, o milimetr delší na každém konci) a
  `build` ho vyřízne z destičky, písmen i barev, u obou směrů. Dno trubky zůstává 1,1 mm (stěna 1,6 mm zapuštěná
  0,5 mm do podložky).
- **Klip pevných 15 mm** (`CLIP_ALONG`) uprostřed strany u brčka, ať je jméno jakkoli dlouhé, a u kulaté destičky
  také. Písmena dál spojuje pás destičky široký 4 mm po celé délce účaří, ale už jen pod nimi, ne pod brčkem.
  Napříč zůstává klip 14 mm (`CLIP_MIN`), aby se uložené návrhy nezměnily.
- Ela podél, 8 mm: 32,5 × 40 × 10,6 mm, 3,0 cm³, bez upozornění.

![Ela podél: klip 15 mm uprostřed, trubka prázdná](img/straw-clip15.png)

Ověřeno: `HeldShapesTest` (6 testů). Nový `test_nothing_reaches_into_the_straws_way_through_the_clip` čte trojúhelníky
STL a hledá nejhlubší bod uvnitř kruhu brčka (Ela podél 6 / 8 / 12 mm a tlustá destička 4 mm). Bez výřezu našel 1,83 mm,
s ním nic. `ToolPageTest` (předvolba `ela` bez upozornění).

Ke zkoušce tisku platí body výše, jen bod 1 je teď jako u krátkého klipu: 15 mm se zacvakne stejně jako 14 mm.

### 9a.1 Oprava: model s klipem nešel vytisknout (31. 10. 2026, session G)

Roman při pokusu o tisk: „Model má díry v povrchu (47 otevřených hran)… skládá se z 73 samostatných těles“. **Chybu
přineslo kolo 2.** Prostor brčka se vyřezával z hotové trubky po její vlastní vnitřní stěně, takže na každém ze 72
segmentů kruhu zůstala ploška nulové tloušťky. Farma takový model neopraví (`farm_tool` lokálně: 45 hran, 72 těles,
`watertight: false`). Test z kola 2 hledal jen to, co zasahuje dovnitř trubky, na vodotěsnost se neptal.

- `_clip` teď vrací plnou tyč a jeden řez (prostor brčka + otvor nahoře), vnitřek trubky tedy vzniká jediným řezem.
- Pás destičky pod klipem je o 0,1 mm kratší na každém konci. Končil ve stejné rovině jako trubka a dělal tam plošky
  bez tloušťky.
- Nový `test_a_straw_topper_is_one_closed_body_a_printer_takes` (obrázky i jméno, oba směry, 6 / 8 / 12 mm).

Lokální mřížka: 336 návrhů brčka, po opravě všechny z knihovny i jméno vodotěsné. Zbývá jiný, starší jev mimo klip: u
loga 2 až 14 hran sdílených víc než dvěma plochami na švech vrstev barev (je i u přívěsku a magnetky z téhož obrázku).
Ty `farm_tool` opraví sám (`repaired: true`, jedno těleso), tisk nezastaví. Příčinu jsem neřešil.

### 9b. Kolo 3: klip kdekoli po obvodu, osa brčka vždy mimo motiv (31. 10. 2026, session G)

Zadání `docs/prompts/brcko-klip-poloha.md`, větev `feature/straw-clip-pos` (stojí na opravě §9a.1). Roman: „možnost
zvolit polohu úchytu po obvodu motivu jako u očka, jen by se osa brčka přizpůsobovala tak, aby nezasahovala do motivu“.

- **Bod na obrysu určí stranu a výšku, ne osu brčka.** Dřív klip stál přímo v bodě, takže bod nahoře dal brčko skrz
  motiv. Teď stojí klip vždy za krajním bodem celé siluety na té straně (`beyond` v `build`), ve výšce bodu.
- **Vzdálenost osy od motivu je stejná jako dosud:** okraj + průměr/2 + 1,0 mm, tedy mezi brčkem a motivem 1,0 mm. Zadání
  říká 0,4 mm, ale s tím by se bod na kraji přestal rovnat dnešnímu modelu, což zadání zakazuje. Větší odstup brčku nevadí.
- **Rameno:** pás destičky (`tab`) sahá od klipu až k bodu obrysu a 4 mm za něj (`arm` v `_clip`), tloušťka destičky, výška klipu.
  Prostor brčka se z něj vyřízne stejně jako dosud. Bod na kraji = rameno 0 = model jako dřív (rozměry i objem hlídá test).
- **Mez 12 mm (`CLIP_ARM`): přichycení s hláškou**, ne omezené úseky. Úchyt v náhledu se dá táhnout po celém obrysu,
  jen klip skočí na nejbližší místo, odkud rameno vyjde (`shape.warn.clip_far`). Omezené úseky by rozbily počítání
  procent po obvodu (poloha je podíl obrysu) a vypadaly by v náhledu jako nefunkční úchyt.
- **Pole „Poloha klipu po obvodu“:** `WHEN` je v pořádku. Na Romanově snímku pole nebylo, protože předvolba `ela` nechá
  „podél“ i po výběru obrázku. `strawPicked` v `param.ts` přepne po výběru obrázku návštěvníkem na „napříč“. Uložený
  návrh se nepřepíná (jde přes `applyValues`). Volbu „podél“ si může u obrázku nastavit zpět.
- **Podél brčka beze změny:** klip 15 mm uprostřed, bez úchytu. Není to zadarmo, chtělo by to vlastní dráhu úchytu po
  jedné straně; další krok, až to Roman bude chtít.
- `param.straw.tip` zastaral už po kole 2 („klip po celé délce“), přepsán.

![Klip na kraji, bez ramene](img/straw-clip-pos-edge.png)
![Klip s ramenem a hláškou o 12 mm](img/straw-clip-pos-arm.png)

Ověřeno: `HeldShapesTest` (`test_the_clip_goes_anywhere_round_the_picture_and_the_straw_stays_beside_it`: kraj = stejné
rozměry a objem jako před kolem 3; 12 % = na boku výš, s ramenem, stejná šířka; trubka prázdná; hláška nad 12 mm; vlevo
zrcadlo), farm_tool: vodotěsné a jedno těleso i s ramenem. Stránka lokálně jako admin (1280 px) s `public/img/logo.png`:
po výběru obrázku napříč a pole vidět, 42 / 34 / 15 / 90 %: šířka vždy 50,8 mm, u 15 % hláška. 390 px jsem tentokrát
neprošel.

Při zkušebním tisku navíc k bodům v §9 sledovat: rameno (nesmí se ohýbat ani při zacvaknutí, když klip stojí s ramenem
přes 10 mm) a že brčko projde podél celé ozdoby bez dotyku motivu.

## 10. Přívěsek: logo Matplace jako výchozí, víc tvarů podložky, tvary jako ikony (31. 10. 2026, session G)

Zadání `docs/prompts/privesek-matplace.md` (TODO #57), větev `feature/charm-matplace`.

### Logo jako vektor

`engines/artwork/colour/matplace.svg` (22,8 kB, odkaz `lib:colour/matplace`). Vznikl skriptem
`engines/artwork/colour/_trace_logo.py` z `public/img/logo.png` knihovnou potracer (`pip install potracer pillow numpy
scipy`): obrázek zvětšený 4×, masky podle tří plochých barev loga (`#2da899`, `#004439`, `#c25941`), lehké rozmazání
masek, obrysy na Bézierovy křivky. Tmavá vrstva je celé logo, tyrkysová a měděná leží na ní bez mezer.

Past: tmavý okraj přecházející do průhledna prochází barvou nejbližší tyrkysové. Bez zákazu tyrkysové u okraje vznikl
kolem loga tenký tyrkysový lem a soubor měl 98 kB.

Je to naše logo, ne CC0: `SOURCES.md` to říká a `ArtworkLibraryTest` teď pravidlo „jen CC0“ výslovně doplňuje o
„our own logo“. V knihovně pro návštěvníky je vidět mezi barevnými (bez příznaku skrytí): vytištěné logo nám nevadí.

### Předvolba

`PRESETS['charm']['matplace']` a `->defaults('preset', 'matplace')`. Výsledek na stránce **61,9 × 34,3 × 5,4 mm**,
4 barvy (cíl 61,9 × 34,4 × 5,4), podíly barev 50,7 / 46,6 / 2,6 % (Roman 51,1 / 46,4 / 2,5 %).

Odchylky od Romanova nastavení:

- **Očko 42 %, ne 38 %.** Poloha je podíl délky obrysu a vektorový obrys je hladší a kratší než obrys z Romanova PNG. Na
  38 % by očko stálo nad písmenem e a šířka by vyšla 59,6 mm. Na 42 % stojí vpravo u e jako na jeho snímku a šířka sedí.
- **Barvy motivu napevno neurčuji.** Jsou to automatické barvy obrázku, stejná cesta a stejné odstíny jako u Romana, takže
  na produkci vyjdou stejně. Napevno je jen šedý podklad (`12_PLA+_sedy`, `name:šedá`, `grey`), protože ten si Roman
  zvolil sám (bez něj by podklad vzal barvu nejnižší vrstvy). Filamenty produkce lokálně nemám, ověřit to jde až tam.
- Stránka nově ukazuje „Začít od předvolby: Logo Matplace“, jako každý nástroj s předvolbou.

![Přívěsek po otevření](img/charm-matplace.png)

### Tvary a ikony

- `BODIES` a `CHOICES` přívěsku: podle obrázku, kruh, **ovál**, obdélník, srdce, šestiúhelník, hvězda. Sourozenci nové tvary
  nedostali.
- **Ovál má pevný poměr 0,7** (`OVAL`), ne pole výšky: jedno pole navíc s `WHEN`, táhlem a texty by přineslo jen volbu,
  kterou u přívěsku nikdo nepostrádá. Jméno i obrázek se do oválu vejdou podle elipsy (`fit: ("ellipse", w, h)`), ne jen do kruhu v něm.
- Šestiúhelník je špičkou nahoru: šířka pole je jeho výška, široký je 0,87 ×. Je to stejný kód jako u podtácku.
- Srdce a hvězda berou obrázek do vepsaného kruhu jako medailon, široké logo v nich vyjde malé. Úzké motivy vypadají líp.
- Čipy: `tools/_choice.blade.php` nahradil tři kopie čipu v `param.blade.php`. Volba `body` s hodnotou v
  `ParametricGenerator::SHAPE_ICONS` má ikonu `shape-<hodnota>` (`partials/icons.blade.php`) a pod ní název. Text je i v `title` a `aria-label`.
  Sourozenci mají ikony zadarmo, ostatní volby zůstávají text. Na 390 px dvě řady, na 1280 px tři, nic nepřetéká.

![Čipy na 1280 px](img/charm-shapes-1280.png)
![Čipy na 390 px](img/charm-shapes-390.png)

### Ověřeno

`CharmShapesTest` (předvolba: rozměry, podíly barev, šedý podklad, farma dá jedno uzavřené těleso; každý tvar s obrázkem i
jménem: šířka, očko na obrysu ve 3 polohách, jedno těleso; čipy ve třech jazycích, sourozenec bez oválu),
`ArtworkLibraryTest`, `HeldShapesTest`, `ToolPageTest`, `ParametricToolsTest`, `ShapeToolsTest`. pint, build. Stránka lokálně
(1280 a 390 px): hodnoty polí po otevření, bez vodorovného posunu, 6 tvarů přes čipy (náhled na 1280 px).

Neověřeno: filamenty na produkci a tisk. Logo má na švech barev pár hran, které farma opravuje sama (§9a.1): model projde,
kalkulace ale může napsat, že byl opraven.

### 10a. Dodatek: očko zapuštěné do destičky (1. 11. 2026, session G)

Roman: „očko zapustit víc do destičky, aby lépe drželo“ (zadání §6), větev `feature/eyelet-deep`.

- `reach = max(0, hole_d/2 − EYE_SUNK)`, `EYE_SUNK = 1,0` mm: celá stěna kroužku leží uvnitř obrysu a otvor sahá 1 mm do
  destičky. Platí pro všechny druhy s očkem kromě medaile, která má dál hole_d/2 + wall/2. Otvor (`hole2d`) se už dřív
  vyřezával z destičky i vrstev, lem a okraj ustupují kroužku, stačilo tedy posunout kroužek.
- Krček jen jako pojistka: přidá se, jen když kroužek překrývá destičku z méně než třetiny plochy. Jinde by trčel.
- Uložené návrhy se změní: model je užší o 2 mm (u otvoru 4,5 mm, stěna 2 mm). **Logo Matplace 59,9 × 34,3 × 5,4 mm**, dřív 61,9.
  Očko je dál vpravo u e, `eye_pos` zůstává 42.

**Čísla spoje, otvor 4,5 mm, stěna 2 mm** (poloměr kroužku 4,25 mm):

| | střed od obrysu | rozpětí spoje na obrysu | plný materiál na obrysu |
|---|---|---|---|
| dřív (půl stěny) | 3,25 mm | 5,5 mm | 5,5 mm |
| teď (otvor 1 mm v destičce) | 1,25 mm | 8,1 mm | 4,4 mm (dvě ramena, mezi nimi otvor) |
| varianta `EYE_SUNK = 0` (otvor těsně u obrysu) | 2,25 mm | 7,2 mm | 7,2 mm |

Zadání chtělo „spoj aspoň průměr kroužku“ a to na obrysu nejde: rozpětí 8,1 mm z 8,5 mm a test hlídá přes 7,8 mm. Otvor do
destičky ale plný materiál přímo na obrysu zmenšuje. Varianta 0 má plného materiálu víc a nezasahuje do písmen; rozhodne
tah za vytištěný kus, ne výpočet. Přepnutí je jedna konstanta (a test rozměrů), viz řádek výš.

![Logo Matplace před a po](img/charm-eyelet-deep.png)

Ověřeno: `CharmShapesTest`: rozpětí spoje v řezu těsně za obrysem, otvor průchozí s lemem, zapuštěnými barvami, zkosením, bez okraje a u
tloušťky 6 mm, jedno těleso i na konci písmene. Farma v 84 návrzích (přívěsek, magnetka, klíčenka; 7 motivů; 4 polohy) s pymeshfix
nic neodmítla. Neověřeno: pevnost tahem, tisk.

**Upřesnění k §9a.1 a §10:** švy barev. Na hlavní větvi je 48 z těch 84 návrhů nečistých a farma je opraví; bez `pymeshfix`
na stroji (lokální Python ho neměl) by je ale odmítla, takže „farma to opraví“ platí jen s ním, a podle `docs/AL.md` ho
produkce má. Kalkulace u nich může napsat, že model opravila. Přesah 0,01 mm mezi vrstvami to není (zkoušeno bez něj, stejný
výsledek), plošky leží ve výšce desky. Příčinu jsem dál nehledal.

## 11. Zarovnané barvy lícem dolů (1. 11. 2026, session G, TODO #58)

Roman u přívěsku s logem: „je lepší při volbě zarovnat všechny barvy tisknout motivem od spoda?“ Zadání
`docs/prompts/barvy-licem-dolu.md`, větev `feature/flush-face-down`.

**Co se otočilo.** Při `flush` u přívěsku, klíčenky, náušnic, ozdoby, magnetu, podtácku, odznaku a přívěsku na tašku
(`FLUSH_DOWN` v `shape_kinds.py` a `ParametricGenerator`, test hlídá, že jsou stejné):

- Barvy leží ve spodních 0,6 mm vedle desky, celá destička je zrcadlená podle svého středu a deska má kapsu odspodu. Na rozdíl
  od medaile se zrcadlí i obrys, očko a lem: obrys přívěsku souměrný není.
- `parts["use"]` je kus otočený pro náhled, díly jsou v rámu celku (`_shared`), v notes `one_plate_required` a `multi_material`.
- **Lem** je pás v úrovni líce (z 0 až 0,6, šířka `edge`, mimo očko), v barvě lemu. Nad rubem nic nestojí, model je tak silný
  jako destička.
- **Zkosení** stránka při `flush` schová (`FLUSH_DOWN_WHEN`), engine ho ignoruje i u uloženého návrhu.
- **Na rub, tedy po otočení nahoru,** se stěhují drážky podtácku (z = t − 0,4 až t), kapsa magnetu, odznaku a přívěsku na
  tašku. Průchozí magnet zůstává průchozí a `magnet_shows` platí dál.
- **Náušnice:** otočení pár prohodí, proto se při tisku lícem dolů levá a pravá vymění: vlevo je jako dřív ta, která čte správně,
  vpravo její zrcadlo.
- **Čep přívěsku na tašku** se v náhledu neotáčí: leží vpravo vedle ozdoby na stejné podlaze jako při tisku.
- **Úchyt očka:** `notes.outline` a `notes.eyelet` zůstávají v soustavě pohledu, kde je i kus otočený. `notes.magnet` je v soustavě
  tisku; stránka z něj čte jen průměr a výšku. Úchyt rámečku (`placeFrame`) se týká jen `compose`, který `flush` nemá.

**Co zůstalo.** Vystouplé barvy, medaile, perníček, písmeno, sušenka, zápich, brčko, otvírák a misky. Ověřeno do bajtu: STL z enginu
v main e0be23c4 a z větve je stejné ve všech 40 variantách: 8 druhů bez `flush` (relief, lem, zkosení) a sušenka, perníček, písmeno,
zápich, brčko, otvírák, medaile a miska s `flush` i bez něj.

**Dvě vady, které jsem našel při stavbě** (`FlushDownTest`, farm_tool `prepare`, díl po dílu, jak jde jedna podložka):

1. Pás lemu řezaný podél vnější stěny desky nechal plošku na každé fasetě obrysu: 91 až 311 těles a farma tělo odmítla. Stejná chyba
   jako vývrt brčka (§9a.1). Teď se kapsa pro lem řeže od 1 mm za obrysem (`band_cut`).
2. Vlásečnice mezi barvami zůstávaly v desce jako stěny bez tloušťky. Kapsa se teď uzavře o 2 × 0,1 mm (`POCKET_CLOSE`), jen u
   nových druhů; v líci tak může zůstat štěrbina do 0,2 mm. Medaile ani tisk lícem nahoru se nemění.

Po opravě (3 obrázky: logo, golfista, kolo; 8 druhů; bez lemu a s lemem; 48 návrhů): **0 odmítnutých dílů**. Těla: 47 čistých, 1
opraví trimesh. Lem: 24 z 24 čistých. Barvy: 36 čistých, 44 s opravou trimesh (plochy obrázku se dotýkají v bodě, na main je to
stejné); pymeshfix nebyl potřeba nikde.

**Řez** (AnycubicSlicerNext 2.0.0.3 CLI, `machine.json`, `process_standard.json` + `ONE_PLATE_PROCESS`, 4× `filament_pla.json`, díly přes
`ThreeMfWriter`):

| návrh | vrstvy | výměny | filament | čas |
|---|---|---|---|---|
| logo 60 mm, tl. 3 mm, `flush`, lícem dolů | 15 | **10** | 3,04 + 1,52 + 1,34 + 0,78 g | 38 min 34 s |
| totéž lícem nahoru (engine z main) | 15 | **10** | 3,13 + 1,52 + 1,34 + 0,78 g | 38 min 54 s |
| logo + lem v barvě desky, lícem dolů | 15 | 10 | 3,06 + 1,52 + 1,34 + 0,78 g | 38 min 53 s |
| podtácek golfista, lem v barvě motivu, lícem dolů | 20 | 4 | 20,07 + 2,15 g | 51 min 40 s |

Pět filamentů na jedné podložce slicer shodí chybou (`0xC0000005`) lícem dolů i lícem nahoru na main, geometrie za to nemůže. Farma
tiskne nejvýš čtyři a stránka to říká (`shape.print.plate.many`).

**Uložené návrhy.** Změní se všechny s `flush: true` u osmi druhů výše, včetně podtácků z předvolby `golf`. Otevřené znovu se postaví
lícem dolů, na objednávce jdou jen jednou podložkou. `ModelFile::onePlateRequired()` to čte z druhu, `tool_params.flush` a
`multi_material`, ne z přepočtu při přípravě zakázky: tu otázku kladou stránka objednávky, `OrderFlow` i stav zakázky při každém
kroku, tool by běžel sekundy, a díly se stejně staví znovu z parametrů (`OrderService::partStl`), takže odvození a geometrie nemohou
ujet. Jednobarevný návrh s `flush` (`multi_material: false`) pravidlem neprojde a tiskne se dál jako jeden kus. Soubor celku uložený
na disku zůstává starý, dokud se návrh znovu neuloží; jedna podložka ho netiskne, jen díly.

**Texty.** `shape.print.plate` (a `.farm`, `.many`, `.medallion`) pro návrhy s `one_plate_required`, `flag.<druh>.flush.hint` a věta v
tipech šesti druhů. **Odchylka od zadání:** `shape.print.multi.farm` jsem nepřepsal. Dál platí pro návrhy, které jedna podložka
nebere: vystouplé barvy s lemem jiné barvy, brčko, otvírák, perníček, písmeno, sušenka a zápich s `flush`. Ty farma opravdu tiskne
jednou barvou, věta o jedné podložce by u nich lhala. Hint `flag.flush.hint` zůstal pro ně ze stejného důvodu. Text říká „díly“, ne
„projekt“: `project.3mf` je celý model jako jedno těleso bez barev (tak to bylo a je i u medaile), barvy jsou v ZIPu dílů.

![Přívěsek s logem a zarovnanými barvami: náhled otočený lícem nahoru](img/charm-flush-down.png)

![Podtácek golfista lícem dolů: lem v úrovni líce](img/coaster-golf-down.png)

**Co ověří až tisk** (nic z toho se zatím netisklo):

- Drobné ostrůvky barvy v první vrstvě (oranžový detail loga, 2,5 %): jestli se chytí na plech.
- Rozšíření hranic barev sloní nohou v první vrstvě, štěrbiny do 0,2 mm z uzavření kapsy.
- Vzhled líce z texturovaného plechu. Roman tiskl zarovnanou medaili na U1; jak líc vyšel, ví on.
- Kapsa magnetu shora: mezi barvou a kapsou při tl. 3 mm zbývá 0,2 mm desky, při nejmenší tloušťce nezbyde nic (dno jsou jen barvy, 0,6 mm).

**Neověřeno:** tažení úchytu očka myší na otočeném kuse, souhlas úchytu je ověřen čísly a snímkem; barvy skutečných cívek z produkce.

## 12. Společné zdobení (13. 11. 2026)

Text, reliéf z fotky a logo na přední i zadní straně medaile, klíčenky, ozdoby a podtácku: seznam `decor`
v parametrech, panel Zdobení, `engines/python/decor.py`. Vlastní text a obrázek nástrojů zůstaly, jak jsou. Vše
v `docs/AR.md`.

## 13. Čelenka s ozdobou (13. 11. 2026, `/tools/headband`)

Větev `feature/headband-tool` z `origin/main` 7dc7f357, zadání `zadani-celenka-nastroj.md` (mimo repozitář).
Úvodní strana nabízela jako první nápovědu „Čelenka s rohy na Mikuláše“ a po odeslání řekla, že čelenku vyrobit
neumíme. Teď ji vyrobí nástroj. **Nikdo ji zatím nevytiskl**: vše níže je z modelu a z řezu, ne z výtisku.

| | |
|---|---|
| adresa, kind | `/tools/headband` (cs, en, es), `headband`, otevírá se předvolbou `hb_horns` (černá čelenka, červené rohy) |
| engine | `engines/python/headband_kind.py` (`param_tool.py` ho volá před ostatními rodinami) |
| ozdoby | `horns`, `cat`, `bunny`, `antlers`, `crown`, `halo`, `unicorn`, `none` |
| díly | `body` (čelenka), `details` (ozdoba; u páru dva kusy, u jednorožce tři); `mount = fused` = jeden kus bez dílů |
| pole | `head` 44–64 cm (výchozí 52), `band` 8–25 mm (12), `thickness` 2–4 mm (2,6), `deco` 60–160 % (100), `spacing` 30–140 mm (70), `tilt` −30 až 30° (0), `deco_t` 3–8 mm (4), `fit` 0,1–0,4 mm (0,2) |
| volby | `decoration`, `head_size` (`custom`, `child` 51, `kid` 54, `adult` 57 cm přes `FILLS`), `mount` (`slot`, `fused`), příznak `teeth` |
| předvolby | `hb_horns`, `hb_cat`, `hb_bunny`, `hb_antlers`, `hb_crown`, `hb_halo`, `hb_unicorn`: ozdoba a dvě barvy |

Obrázky: `docs/img/headband-<ozdoba>.png` (každá ozdoba nasazená), `headband-front-all.png` (všechny zepředu),
`headband-horns-plate.png` (jak leží na podložce), `headband-horns-fused.png`, `headband-page-390.png`,
`headband-page-1280.png`, `headband-preview-390.png`, `headband-preview-1280.png`.

### 13.1 Tvar

- **Oblouk podle obvodu hlavy.** Šířka hlavy = 0,27 × obvod, vnitřní šířka čelenky = 0,83 × šířka hlavy (aby držela):
  obvod 52 cm → hlava 140 mm → čelenka uvnitř 116,5 mm široká a 111,8 mm vysoká. Nad nejširším místem je oblouk
  půlelipsa 1,22× vyšší než kruh, pod ním nohy pokračují 38° dovnitř. Konce se na posledních 28 mm ztenčují na 72 %
  tloušťky a končí kuličkou, aby netlačily za ušima. Poměry (0,27, 0,83, 1,22, 38°) jsou odhad z rozměrů běžných
  čelenek, ne měření na hlavách: první výtisk je má potvrdit.
- **Zoubky** uvnitř od konců po 25° nad nejširší místo: trojúhelníky 1 mm vysoké po 3,2 mm, jdou vypnout.
- **Ozdoba je plochá silueta v rovině oblouku.** Kreslí ji jedna funkce (základna na y = 0, roste nahoru, pro pravou
  stranu hlavy; levá je zrcadlová) a jeden řádek registru `DECOR` říká, kde stojí: `pair` (dvě, `spacing` od sebe
  po oblouku) nebo `centre`, kde má čepy a jak moc sleduje sklon čelenky (zaječí uši 0,35, parohy 0,5, kočičí 0,6,
  rohy 1 = kolmo na čelenku). **Nová ozdoba = funkce + řádek v `DECOR` + výška v `NATURAL` + barvy v `PAINT`, pak
  hodnota v `CHOICES`/`WHEN`, v `KINDS` routeru a texty.** Siluetu pod základnou prodlužuje engine sám a ořízne ji
  obrysem čelenky s mezerou 0,25 mm, takže každý tvar sedí na oblouku při jakékoli velikosti hlavy a náklonu.
- Vnitřek uší, drahokamy korunky a drážky rohu jednorožce jsou zapuštěné 0,6 mm do líce (u provedení vcelku 0,4 mm,
  protože líc leží na podložce).

### 13.2 Tisknutelnost: rozhodnutí a důvody

- **Čelenka leží na boku.** Oblouk je nakreslený v rovině podložky a vytažený o šířku pásku. Vrstvy běží po oblouku,
  tedy ve směru, ve kterém se čelenka ohýbá; nic nevisí. Nastojato by se lámala mezi vrstvami a potřebovala podpěry.
- **Ozdoba je zvlášť díl do kapsy** (`mount = slot`, výchozí). Důvod jsou barvy: čelenka i ozdoba v jedné rovině
  vcelku by ve dvou barvách znamenaly výměnu filamentu v každé z 60 vrstev (u ACE asi 2,7 min na výměnu, `docs/AL.md`
  §10.5). Zvlášť tištěná ozdoba je 4 mm tlustá, tiskne se naplocho vedle čelenky ve své barvě a po dílech nemá
  žádnou výměnu. Dole má rybinový čep (krček 5 mm, kořen 7,6 mm, hloubka 3,6 mm), který se zatlačí zepředu do kapsy
  v nálitku na čelence (stěny 2,2 mm, dno kapsy 0,2 mm pod ozdobou). Tahem od hlavy drží rybina, protlačení dozadu
  brání dno kapsy, **dopředu drží jen tření**: stránka proto radí kapku lepidla. Vůle `fit` 0,2 mm na stranu je
  v „další rozměry“. Je-li pásek užší než ozdoba silná + 1 mm, kapsa je průchozí a ozdoba je silná jako pásek.
  Kolem nálitku má ozdoba patku, takže čep má nad sebou ozdobu při každém náklonu.
- **Vcelku** (`mount = fused`): siluety vyrůstají z čelenky, líc je na podložce, jeden kus v jedné barvě, nic se
  neskládá. `partsOf` vrací `[]`.
- **Jedna čelenka, víc ozdob:** rohy, kočičí uši, zaječí uši a parohy mají stejný čep; při stejné rozteči a obvodu
  hlavy sedí do stejných dvou kapes. Korunka má dvě kapsy jinde, svatozář a jednorožec uprostřed.
- **Na podložce** (`all`): ozdoby leží uvnitř oblouku, když se tam vejdou (řada nebo sloupec, i otočené o 90°),
  jinak vedle čelenky nebo pod ní, podle toho, co dá menší plochu. Výchozí dětská čelenka s rohy zabere
  121,7 × 116,4 mm. Díly nesou `_shared`: `body` i `details` stojí tam, kde je má celek, takže na jedné podložce
  se dvěma filamenty neleží na sobě. Nad 240 mm přijde upozornění `headband_plate` (díly se pak tisknou po sobě).
- **Největší zadání** (hlava 64 cm, pásek 25 mm, 4 mm, korunka 160 %): 151 × 144 × 25 mm. Čelenka sama se na
  250 × 250 mm vejde vždy, dělit ani natáčet se nemusí.
- **Prasknutí při nasazení.** Engine počítá protažení krajního vlákna: půlkruh rozevřený na koncích se nejvíc ohýbá
  nahoře, ε = (t/2) · 2δ/(πR²). Výchozí dětská čelenka (2,6 mm): 0,45 % při nošení, 1,11 % při nasazování (δ počítáno
  1,6× rozdíl hlava − čelenka + 20 mm). PLA snese řádově 2 %, PETG zhruba dvojnásobek. Nad 1,4 % engine varuje
  (`headband_stiff`: uberte tloušťku, nebo PETG). Je to výpočet na zjednodušeném tvaru, žádná zkouška.
- **Materiál.** Nástroje materiál nevybírají (volí se v kalkulaci a v zakázce), proto ho říká text: tip pod náhledem,
  nápověda u tloušťky a FAQ doporučují PETG, PLA „při 2,6 mm drží, ale je křehčí“. Výchozí materiál podle nástroje
  by byl zásah do kalkulace a farmy; viz otevřené otázky.

### 13.3 Kontrolní řezy (místně, OrcaSlicer 2.4.0-beta, profily farmy `machine.json` s plochou 250 × 250, `process_standard` 0,2 mm, 2 stěny, 15 %)

| co | materiál | čas | gramy | výměny | podpěry |
|---|---|---|---|---|---|
| dětská (52 cm) s rohy, oba díly na jedné podložce, jedna barva | PETG | 37 min 41 s | 15,65 | 0 | žádné |
| totéž | PLA | 29 min 22 s | 13,48 | 0 | žádné |
| jen čelenka | PETG | 28 min 24 s | 11,61 | 0 | žádné |
| jen rohy | PETG | 8 min 29 s | 3,57 | 0 | žádné |
| **dvě barvy na jedné podložce** (3MF, extruder na díl, `ONE_PLATE_PROCESS`) | PETG | **1 h 21 min 13 s** | 12,01 + 4,03 = 16,04 | 20 | žádné |
| totéž | PLA | 1 h 14 min 38 s | 10,38 + 4,01 = 14,39 | 20 | žádné |
| vcelku s rohy (`fused`) | PETG | 34 min 53 s | 15,21 | 0 | žádné |
| školák (54 cm), zaječí uši | PETG | 55 min 30 s | 25,07 | 0 | žádné |
| dospělý (57 cm), parohy | PETG | 51 min 17 s | 20,73 | 0 | žádné |
| hlava 64 cm, pásek 25 × 4 mm, korunka 160 % | PETG | 1 h 36 min 40 s | 43,25 | 0 | žádné |

„Žádné podpěry“ znamená: řez se zapnutými podpěrami (`enable_support 1`, strom, práh 30°) dal stejný čas a gramy
jako bez nich a v G-kódu není jediný úsek podpěr.

**Cena** podle výchozích sazeb z `config/farm.php` a `FarmSeeder` (35 Kč/h, PETG 1,40 Kč/g, PLA+ 1,30 Kč/g, 30 Kč
zakázka, nejméně 99 Kč, DPH 21 %, zaokrouhlení na 10 Kč; produkční sazby mohou být jiné): dětská s rohy v jedné
barvě **120 Kč** (pod minimem zakázky), ve dvou barvách na jedné podložce **130 Kč** v PETG a 120 Kč v PLA+,
vše bez dopravy. Po dílech na dvou podložkách (28 + 8,5 min, 15,2 g) vychází vzorcem rovněž 120 Kč. Ceny jsem počítal vzorcem `PriceCalculator` z čísel řezu, kalkulací na webu ne.

Dvě barvy na jedné podložce stojí 20 výměn (ozdoba má 20 vrstev) a čas z 38 min na 1 h 21 min. Farma jednu podložku
zvolí sama, když jsou cívky obou dílů v jednom stroji s měničem (`PrepareFarmOrder::prepareOnePlate`); jinak tiskne
po dílech bez výměn. Tenčí ozdoba (`deco_t` 3 mm) = 15 výměn.

### 13.4 Úvodní strana

- `IntakeRouter::TOOLS['headband']` (velikost = obvod hlavy 440–640 mm, 2 barvy, jen slova), `KINDS['headband']`
  (ozdoba v `params.kind`), rodina slov `headband` v `WORDS` před `pet` (kočičí a zaječí uši by vzal mazlíček),
  `headbandKind()` čte ozdobu ze slov pro odhad bez modelu. Pravidla zadání pro model se neměnila (větev
  `feature/home-create-direct` je má na starosti); co je `kind`, říká modelu řádek katalogu.
- `resources/js/calc/intake_preload.ts`: obvod hlavy do pole `head` (jen nad 440 mm) a klepnutí na předvolbu `hb_<kind>`.
- `config/home.php`: `mikulas.1` čeká `headband`; `steady.3` je 3D mapa místo náhradního dílu (jediná další
  nápověda, která vedla na člověka); `christmas.4` čelenka s parohy místo mapy; `easter.4` zaječí uši;
  `halloween.4` kočičí uši; nová událost `carnival` (20. 2., 40 dní předem) s korunkou a jednorožcem.
  Texty v `lang/src/headband_hints.json`. 122 nápověd, klíčovým odhadem 122 ze 122 tam, kam config říká;
  38 zlatých případů (6 nových pro čelenku: cs, en, es, s fotkou i bez), 38 z 38.

### 13.5 Testy

`HeadbandToolTest` (5): oblouk podle hlavy a na boku, zoubky, napětí a varování; každá ozdoba jako plochý díl
v kapse (díly dávají celek, složená stojí jako nošená, překryv dílů je chyba se slovy); vcelku = jedno těleso;
uložený návrh nese díly, barvy a `designParts`; stránka ve třech jazycích s poli, předvolbami a texty varování.
`IntakeHeadbandTest` (2): slova tří jazyků → nástroj a ozdoba, co patří jinam, zůstává jinde, odpověď modelu,
katalog; předání na stránku nástroje.

### 13.6 Co není ověřené

- **Skutečný tisk.** Nikdo čelenku nevytiskl: velikost na hlavě, přítlak, pohodlí konců a zoubků, vůle čepu v kapse
  (0,2 mm), jak drží ozdoba bez lepidla, vzhled nálitku a patky, pevnost v PLA. Proto v katalogu není `verified`.
- Výpočet napětí a poměry oblouku jsou odhad, ne měření.
- Zakázka na farmě nebyla projeta: po dílech, na jedné podložce se dvěma cívkami (`_shared` drží díly na místě;
  v testu je jen `designParts` a názvy dílů), věž vedle čelenky. Řez dvou barev jsem dělal vlastním 3MF
  a profily farmy, ne cestou `PrepareFarmOrder`.
- Náhled v prohlížeči jsem viděl na 390 a 1280 px v Chromu bez grafické karty; telefon ne.
- Živý model routeru jsem nevolal (zadání); odhad klíčovými slovy je ověřen.

### 13.7 Otevřené otázky

1. **Text na boku (jméno) není.** Společné zdobení (`decor.py`) klade věci na rovnou plochu desky; čelenka má jen
   svislou zakřivenou stěnu. Vystouplé písmo by na ní při tisku na boku viselo, vyryté by pásek zeslabilo v místě
   ohybu. Cesta bez velkého zásahu: jméno jako další ozdoba do kapsy (písmena stojící na čelence), případně štítek
   na ozdobě. Neudělal jsem.
2. **Výchozí materiál.** Nástroj umí PETG jen doporučit slovy. Má kalkulace u čelenky předvolit PETG?
3. **Stěny.** Pásek 2,6 mm se řeže se 2 stěnami a výplní; 4 stěny by daly plný pásek po oblouku. `wall_loops` není
   v `ModelFile::PROCESS_HINTS` (záměrně úzký seznam), proto to návrh neumí říct.
4. **Jedna podložka, nebo po dílech?** Dvě barvy na stroji s měničem dnes znamenají jednu podložku a 20 výměn
   (+43 min). Po dílech je to bez výměn, ale dvě úlohy. Rozhodnutí farmy, ne nástroje.
5. `OrderService::ASSEMBLED` + jedna podložka: ostatní skládané nástroje (krabička s víkem, stojánky) `_shared`
   nemají a jejich díly se staví každý od nuly. Jestli se na jedné podložce nepřekryjí, jsem neověřoval; všiml jsem
   si toho při čtení `prepareOnePlate`.
6. Texty nápověd, které správce změnil na `/admin/intake/hints` (nastavení `home.hints`), mají přednost před
   `lang`: kde má produkce u události vlastní texty, nové příklady (`steady.3`, `christmas.4`, `easter.4`,
   `halloween.4`) se tam samy neobjeví, dokud je správce nepřepíše nebo nevrátí výchozí.
Druhé kolo (13. 11. 2026, `feature/dilna-zdobeni-2`): pozadí fotky pryč, pohled s otočením a tažení zdobení v náhledu,
texty v kroku Vstup, reliéf ve vlastní barvě, oprava 3MF farmy pro díly nad podložkou a kopie. `docs/AR.md` §12.

## 14. Klíčenka a přívěsek jsou jeden nástroj, očko nahoře (1. 12. 2026, `feature/keychain-merge`)

Zadání Romana: „klíčenka z obrázku ve tvaru obrázku je dobrá, tu bych nechal jako výchozí, očko ale umístit nahoru,
sluč je; ozdoba na tašku by si taky zasloužila z obrázku jako výchozí.“

- **Jedna stránka `/tools/charm`**, česky „Klíčenka nebo přívěsek z obrázku“. Otevře se jako dosud (tvar obrázku, logo
  Matplace, předvolba `matplace`, v nabídce „Z obrázku“). Druhý začátek je předvolba `name` („Se jménem“): obdélníková
  destička se jménem Jana, bez obrázku, očko nahoře. Odkaz „Poskládat z vrstev“ vede do skladby s klíčenkou
  (`COMPOSED['charm'] = 'keyring'`, texty `param.compose.more.charm` a `param.compose.open.charm`).
- **`/tools/keychain`** (i `/en`, `/es`) dělá 301 na `/tools/charm?preset=name` (co bylo v adrese, jde s sebou, `form` a `from`
  ne). Výjimka: `?from=<uuid>` návrhu s `origin_ref` `keychain` nebo `compose` otevře starý editor beze změny (rychlý formulář,
  resp. skladbu) – `ToolsController::keychain`. Generátor `keychain` zůstává (`ParametricGenerator::RETIRED`): staré návrhy,
  opakované objednávky, testy. Z katalogu zmizel: `config/tools.php`, `config/landing.php`, `lang/*/tools_seo/keychain.php`,
  výběr na dárky, odkazy v patičce, seznam partnerů, sezónní příklady na úvodní straně (`charm`), hledací slova (přešla
  k `charm`), `tool_intents`. Obsah SEO se sloučil do `tools_seo/charm` (otázka „Čím se liší od klíčenky?“ je pryč, FAQ má
  nejvýš šest otázek, title do 60 a description do 155 znaků) a do `landing.charm`.
- **Očko nahoře** (`eye_at`, volba `top` | `free`, jen u `charm`). `top` je nejvyšší bod vnějšího obrysu nad těžištěm plochy
  (x těžiště, díry se odečítají; kde je tam mezera – prohlubeň srdce, mezera mezi písmeny – vezme se nejbližší svislice
  s materiálem), očko je zapuštěné do desky jako dosud (`EYE_SUNK`), otvor celý použitelný. `shape_kinds._top_above_centre`.
  **Návrh bez `eye_at` je `free`**: `clean()` doplní `free`, takže starý návrh se postaví bajt od bajtu stejně (test
  `KeychainMergeTest`). Stránka se otevírá s `top`; tažení úchytu v náhledu i posuvník `eye_pos` přepnou na `free`
  s tažnou hodnotou, volba „Nahoře“ vrátí očko nahoru; návrh uložený bez klíče se znovu otevře jako `free`. Poznámky
  `eyelet` a `outline` v odpovědi jsou stejné jako dřív, úchyt sedí na očku. Z předvolby `matplace` zmizelo `eye_pos: 42`.
  Ornament, náušnice, medaile ani ostatní nic nezměnily (nemají volbu, výchozí zůstal).
- **Zdobení u přívěsku** (`ParametricGenerator::DECOR`, `shape_kinds.DECORATED`): text, reliéf z fotky a logo, přední i zadní
  plocha, stejný panel jako u medaile a podtácku. Přední strana patří obrázku nebo jménu (vystouplý text by v barvách
  obrázku zapadl), proto má přívěsek s obrázkem nebo jménem zdobení **jen vzadu**: stránka nabízí jen zadní stranu
  (`DecorOptions.faces`, poznámka `decor.note.back_only`) a `clean()` přední stranu přesune na zadní. Holá destička bez
  obrázku a jména (jen zdobení) bere obě strany a je z obdélníku.
- **Ozdoba na tašku** (`/tools/bag-charm`) se otevírá s obrázkem: předvolba `matplace` (logo, tvar obrázku, barvy, šířka 55 mm,
  aby žádná čára loga nebyla pod hranicí tisku; při 45 mm se objevilo `thin_lines`) a `name` („Se jménem“). Čep zůstává.
- **Domovský rozcestník:** jedno místo místo dvou. Slova „klíčenka“, „keychain“, „llavero“ patří do regulárního výrazu
  `charm`; věta „Klíčenka se jménem Petr“ otevře přívěsek s `line1`, `body = rect` a bez obrázku (`IntakePrefill`), „klíčenka
  z loga“ přívěsek s obrázkem. `IntakeRouter::DECORATED` má `charm` místo `keychain`.
- Texty: `lang/src/keychain_merge.json`, `lang/src/keychain_merge2.json`, `lang/*/tools.php`, `param.php`, `tools_seo/charm.php`,
  `landing.php`. Blog `klicenka-a-privesek-z-obrazku` přepsaný na jeden nástroj.
- Neověřeno: obrázky karet a příkladů (`public/img/tools/charm-*`) se nepřegenerovaly; stránka v prohlížeči se
  zkoušela z vykreslených stránek, ne z běžícího serveru.


### 14b. Klíčenka podle společného vzoru: pásma cen, dlaždice, sbalené nastavení (1. 12. 2026, část 2)
- **Pásma cen** (`CharmPrice`, nastavení `charm_prices` v administraci farmy hned pod `statue_prices`): dvojice `[do mm nejdelší
  strany, Kč s DPH za kus]`. **Ve výchozím stavu prázdné** (žádná živá částka): bez pásma, u jiného souboru než `charm` a nad
  posledním pásmem platí vypočtená cena přesně jako dosud (testy `CharmPriceTest` porovnávají celý rozpis). Pásmo se
  účtuje tak, jak je zadané (i pod vypočtenou cenou), protože stránka ukazuje právě tu cenu; nad poslední pásmo žádná
  podlaha. Tolerance 2 % jako u soch. Počítá se v `OrderService::priceFor` (`withCharmPrice`), takže kupón, měna, kusy a změna
  velikosti po vytvoření zakázky jdou stejnou cestou; server rozhoduje, číslo ze stránky se nikdy nepřijímá. Stránka dostane
  pásma pro 1 až 64 kusů už v měně návštěvníka (`CharmPrice::forPage`) a tlačítko ukáže „Objednat za X“ (`param.go.buy`), bez ceny
  „Přejít k tisku“ (`param.go.print`); s cenou je pod tlačítkem pravdivá věta `param.go.hint.priced`.
- **Dlaždice**: kroky v navigaci jsou Tvar (začátek, obrázek nebo jméno, tvar jako dlaždice), Očko (nahoře / jinde / bez očka;
  `eye_at` a jeho třetí rádio `data-eye-none`, které param.ts drží v souladu s políčkem `eyelet`), Velikost (šířka), Barvy.
  Vše ostatní (`ParametricGenerator::CHARM_PLACE`, zdobení, materiál, kusy) je v jednom sbaleném bloku „Další nastavení“
  (`#tool-more`; kroky ho otevírají). Staré vstupy mají všechna `data-*`, takže undo, předvolby, předvyplnění i `?from=` jedou dál.
- **Vstup** zůstává stávající okno pro obrázek (`imgwin`, sdílené obrázkovými nástroji). Sdílené `_figure_drop` se nepoužilo:
  celé je řízené `figure.ts` (formulář busty, souhlas, tlačítko „Vytvořit“ spouští generování z fotek), tedy by vyžadovalo
  úpravu jeho JS, kterou vlastní jiná session.
- **Když to stroj odmítne**: hned se ukáže věta a odkaz na nahrání vlastního modelu (`#charm-refused`). E-mail „dáme vědět“
  nejde přes stávající `ModelLeadController`: ten vyžaduje už vytvořený vlastní model (`generated`/`paint`) a posílá odkaz na něj;
  bez modelu by potřeboval novou tabulku a endpoint (migraci), proto se nestavěl. Žádný slib, že se ozve člověk.

## 15. Řetěz tištěný vcelku (1. 12. 2026, `/tools/chain`, `feature/chain-tool`)

Zadání: `docs/prompts/retez-bling.md`. **Nikdo ho zatím nevytiskl**, vše níže je z modelu a z řezu. Proto je schovaný:
`TOOL_CHAIN=true` v `.env` ho pustí ven (do té doby ho otevře jen správce), po zkušebním tisku se nastaví `CHAIN_GAP_MM`.

| | |
|---|---|
| engine | `engines/python/chain_kind.py` (kind `chain`) |
| typy článku | `cuban`, `round`, `flat` (řádek v `SHAPES`: šířka drátu, poměr délky, výška drátu, zkosení, zesílení na rampě) |
| pole | `length` 8–120 cm (natažený řetěz, vyjde na celé články), `width` 20–50 mm (šířka článku) |
| volby | `link`, `heft` (20 / 28 / 35 / 45 mm přes `FILLS`), `closure` (`closed`, `lock`, `open`) |
| předvolby | `chain_head` 70 cm, `chain_neck` 50 cm, `chain_wrist` 20 cm, `chain_keys` 10 cm; otevře se `chain_head` ve zlaté |

### 15.1 Tvar

- **Článek je sedlo pancéřového řetězu.** Drát ve dvou čtvrtích leží na podložce (pod sousedem) a ve dvou ho přelézá. Všechny články
  jsou stejné a jen posunuté, takže dva sousedé jsou vždy skutečně provlečení a mezera je všude jedna.
- **Mezera** `engines.chain.gap_mm` (0,4 mm = dvě vrstvy) je svislá mezera v místě, kde drát přechází přes souseda; jinde je větší.
- **Bez podpěr**: rampy 50°, zvednutá čtvrť je krátký most nad drátem souseda (nejdál od opory 4 mm u článku 35 mm, 2,5 mm u 20 mm,
  6 mm u 50 mm). Proto je šířka omezená na 50 mm.
- Zadání psalo střídání článků po 45° (nastojato). Takový článek stojí na jedné hraně, převažuje a je skoro dvakrát vyšší; sedlo leží
  na dvou ploškách (článek 35 mm: 2 × 115 mm²). Karabinka není: pružný jazýček chce vlastní zkoušky.
- **Zámek** (`lock`): dva stejné ploché půlčlánky s mezerou a kolíky. Druhý se překlopí podle delší osy, mezery jsou pak proti sobě
  a kolíky padnou do děr (průnik obou půlek v modelu 0 mm³, vůle 0,12 mm na průměr, zkusí až tisk).

### 15.2 Na podložce

- Dva články se proti sobě v rovině otočí jen o změřený úhel (`reach`: 24–38° podle typu). Z něj je poloměr zatáčky. Řada, uzavřený
  **prstenec** (zaoblený čtverec, i pro otevřený řetěz s jedním místem volným), jinak **hranatá spirála**. Had s těsnými otočkami by
  při tomhle poloměru zabral víc místa než spirála.
- Po rozložení se měří všechny sousední páry i řady mezi sebou (`_apart`); rozložení, které mezeru nedrží, se nepoužije.
- 70 cm kubánský 35 mm: 24 článků, 236 × 236 × 16 mm, vejde se na 250. Nad 240 mm upozornění `chain_big` (do 405 mm).
- Krátký uzavřený řetěz (náramek) naplocho uzavřít nejde: dostane zámek a řekne to (`chain_locked`).
- Delší řetěz po dílech na víc desek není: do 120 cm a 50 mm se vejde na 420 mm.

### 15.3 Farma

- `printHints` bez podpěr, `process` návrhu `brim_type = no_brim` (nově v `ModelFile::PROCESS_HINTS`): profil S1 jinak brim u celého
  řetězu sám přidá a ten by články v první vrstvě spojil.
- **Cena hned** (`ParametricGenerator::QUOTED`, `POST /api/tools/param/quote`, `OrderController::toolQuote`): stejný výběr cívky
  a stejný odhad jako čekající zakázka, test porovnává obě čísla. Během přepočtu tlačítko říká „Přejít k tisku“, aby u něj nebyla
  cena předchozího návrhu. Stránka jde rovnou do zakázky.

### 15.4 Řez (OrcaSlicer, profil Anycubic Kobra S1 0.4, 0,2 mm, PLA Silk 230 °C / 55 °C, 2 stěny, 15 %, bez podpěr a brimu)

| co | gramy | čas |
|---|---|---|
| kubánský 70 cm, 35 mm | 111 g | 4 h 49 min |
| kulatý drát 70 cm, 35 mm | 87 g | 3 h 49 min |
| plochý 70 cm, 35 mm | 70 g | 3 h 2 min |
| náramek 20 cm, 20 mm, zámek | 15 g | 52 min |
| tři články 35 mm | 14 g | 36 min |

Odhad farmy před řezem (`PreSliceQuote`) u kubánského 70 cm: 114 g a 3 h 28 min, cena 380 Kč. Gramy sedí, **minuty jsou o 28 % níž**
než tenhle řez (profil z instalace, ne ladění farmy). Po prvním tisku porovnat a případně pro řetěz přidat koeficient.

### 15.5 Co ověří zkušební tisk

`retez-3-clanky-mezera-0.4.stl` a `-0.6.stl`: nespečou se články, rozhýbou se v ruce, jak vypadá spodek mostů. 0,5 mm zkoušet nemá smysl,
vrstva je 0,2 mm. Dál kolíky zámku, jak se řetěz skládá na krku (v modelu se články ohnou přes plochu jen spolu s natočením) a minuty.
Teprve po tisku: rozcestník hlavní strany (slovo „řetěz“), článek blogu, Shorts.
