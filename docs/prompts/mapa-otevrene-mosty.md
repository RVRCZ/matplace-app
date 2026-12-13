# Zadání: otevřené mosty na mapě z měření (13. 12. 2026, větev `feature/map-open-spans`)

Roman po tisku mapy Plzně na Core One INDX (`map-4974037-1336696-180-barvy.3mf`, střed 49.74037, 13.36696, deska
180 mm), jeho slova: „otevřený průjezd, bylo by to dobré i u mostů nad řekami, ale někdy jsou oblouky dlouhé na
přemostění a museli bychom dát jemné podpěry“.

Výchozí stav (`engines/python/map_measured.py`, `docs/W.md` oddíl 16): most je jen nad vodou nebo na čáře ZABAGED 73,
vršek rovně od břehu k břehu, pod ním plno. Kde se dvě cesty kříží, vyhraje barva podle pořadí kolej > silnice >
pěšina a obě leží na stejné zemi; nikdo neví, která vede nahoře. Lávky z měřených výšek se hledají jen nad vodou.
Mapy se tisknou bez podpěr sliceru (tryska 0,4, vrstva 0,2).

## Co postavit

1. **Kdo vede nahoře**: na křížení silnice / koleje / pěšiny rozhodnout z dat, která už máme: čáry mostů ZABAGED 73
   a rozdíl změřeného povrchu (DMP) a holého terénu (DMR). Horní cesta má svou barvu na rovné mostovce ve změřené výšce
   od opěry k opěře, dolní pokračuje pod ní ve své barvě na zemi.
2. **Otevřený průjezd**: pod mostovkou skutečný otvor (deska aspoň 0,8 až 1,0 mm), zem / dolní cesta / voda vede
   skrz; totéž u mostů nad vodou. Síť uzavřená, každé barevné těleso platné, žádné zdvojené stěny. Otevřít jen tam,
   kde světlost v měřítku tisku stojí za to (asi 0,8 až 1,0 mm), jinak plný most jako dosud.
3. **Lávky nad silnicí a kolejí**: hledání z výšek rozšířit na úzké rovné nezelené pásy asi 4 m a víc nad silnicí
   nebo kolejí, které na obou koncích dojdou na zem.
4. **Dlouhá pole**: otvor, který tiskárna nepřemostí (profil farmy asi 10 mm), potřebuje pomoc: (a) skutečné pilíře,
   kde je data ukazují nebo kde most zjevně na něčem stojí; (b) jinak jemné podpěry přímo v modelu: tenká žebra po
   nejvýš 10 mm, na odlomení (jedna čára 0,45 mm, mezera jedné vrstvy pod deskou), v barvě, která tam už je. Počty
   do `notes`.
5. **Přepínač** `maps.measured.open_spans` / `MAP_MEASURED_OPEN_SPANS` (výchozí zapnuto), předaný jako
   `detail.open_spans`, aby se produkce mohla vrátit k plným mostům.
6. **Díly složené mapy**: most na hraně dílu nesmí nechat otevřenou hranu v boční stěně; stačí pravidlo „most u okraje
   desky zůstává plný“.

Dodatky téhož dne: tenká bílá čára přes řeku na výtisku je plynovod (ZABAGED 89), ne lávka: potrubí smí zůstat plné,
když by otevřené bylo křehké. Stromy uříznuté okrajem desky jako vysoká stěna jsou správně (díly musí lícovat), neměnit.
Žehlení jen na silnicích: samostatný commit téže větve (`maps.ironing_roads`).

## Ověření

Místo z Plzně postavit před a po; síť uzavřená po tělesech, otvory opravdu průchozí, počty trojúhelníků, obrázky před
a po do `C:\Users\roman\Desktop\mapa-viadukty\`; kontrolní řez Orca 2.5 s profilem Core One INDX, pokud jde.

## Co vzniklo

Viz `docs/W.md`, oddíl „Otevřené mosty“ (rozhodnutí, čísla, co není ověřené).
