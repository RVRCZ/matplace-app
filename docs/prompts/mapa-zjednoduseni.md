# Zadání: zjednodušená mapa z měření pro měřítka nad 500 m (13. 12. 2026, větev `feature/map-generalise`)

Roman, 13. 12. 2026: „u mapy nad 500 m se detaily tisknou docela špatně celkově“ a „chci vidět návrh zjednodušené mapy
pro měřítka nad 500 m“. Vytiskl venkovskou mapu třídy 500 m (pole s brázdami, ploty zahrad, jednotlivé stromy, domy,
řeka; `map-4966855-1337060-180-barvy.3mf`) a vypadá dobře. Větší výřezy na téže desce 180 mm (1 km = 1 : 5 600,
2 km = 1 : 11 000) ne: dům má asi 2 mm, stromy jsou šum, mezi špičkami se táhnou vlákna.

Výchozí stav: `engines/python/map_measured.py`, `app/Domain/Tools/MapBuilder.php`, `config/maps.php`, `docs/W.md`
oddíl 16. Tiskne se v 8 barvách na Prusa Core One INDX, tryska 0,4 mm, vrstva 0,2 mm, deska obvykle 180 mm.

## Co postavit: NÁVRH k nahlédnutí (prototyp za přepínačem, výchozí vypnuto)

Zjednodušení mapy podle měřítka tisku, tedy podle metrů na milimetr tisku (ne podle výřezu: 1 km na desce 360 mm je
zase jemný detail). Myslet jako kartograf s tryskou 0,4 mm: každá vytištěná věc má aspoň asi dvě šířky trysky
(0,8 až 0,9 mm) a stojí za své vrstvy. Úrovně (prahy rozhodnout a zdůvodnit tryskou):

- **podrobná** (dnešek, asi do 500 m na 180 mm): beze změny, výstup bajt po bajtu stejný;
- **střední** (asi 1 km na 180 mm): bez plotů; pěšiny jen důležité nebo žádné; silnice na tisknutelné minimum a
  proředěné podle třídy (průjezdné nechat, pahýly do dvorů pryč); domy: kůlny a drobné přístavky pryč, domy blíž než
  tisknutelná mezera spojit do bloků, zjednodušit obrysy, barva střechy podle většiny, nejmenší půdorys asi 1,2 mm;
  stromy: les jako jedna hladká zvednutá plocha (žádné špičky), jednotlivý strom jen velký; voda: potoky na
  tisknutelnou šířku nebo pryč; převýšení domů, pokud pomůže (říct kolikrát); otevřené mosty jen kde otvor stojí za to;
- **hrubá** (2 km a víc): zástavba jako bloky, hlavní silnice a železnice, lesy, voda, terén.

Železnice, památky (`MapMonuments`), pruh se jménem, hrany desky a díly složené mapy fungují dál; díly se na hranách
potkají (úroveň pro celou kompozici, ne po dílech).

Přepínač `maps.measured.generalise` / `MAP_MEASURED_GENERALISE`, výchozí false, předaný jako `detail.generalise`;
vypnuto = výstup stejný jako na main (ověřit na jedné stavbě).

## Co musí Roman vidět

Složka `C:\Users\roman\Desktop\mapa-zjednoduseni\`: aspoň dvě místa × výřez 1 km (a jeden 2 km) na desce 180 mm:
Plzeň 49.74037, 13.36696 (město) a venkov s řekou 49.66855, 13.37060 (mapa, kterou tiskl). Ke každému vedle sebe
„dnes“ a „zjednodušeně“: shora, šikmo a výřez 40 × 40 mm zvětšený s měrkou čáry trysky 0,4 mm; barevné 3MF obou
variant; krátký `NAVRH.md` (úrovně, prahy, co se kde vypouští a proč, počty před a po, odhad času tisku a výměn
nástrojů z místního Orca 2.5, otevřené otázky s doporučením).

## Pravidla

- Test v PHP: přepínač se předává, vypnuto = beze změny. Spustit `MapMeasuredTest`, `MapVillageTest`,
  `MapSideFreeTest`, `MapMoveTest`.
- `docs/W.md` (oddíl 16) a toto zadání. Bez nasazení, bez ssh, bez migrací, bez merge; větev pushnout.
