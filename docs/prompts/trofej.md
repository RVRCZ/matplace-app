# Trofej: figura na podstavci s cedulkou, i v sérii se jmény (Roman, 2. 12. 2026)

Roman objednal hranatého zlatého medvěda na černém podstavci s nápisem „Hráč sezóny“ přes stránku mazlíčka a řekl:
„vlastně vytvářím trofej – udělat speciální tool na trofeje s různými podstavci?“ Rozhodnutí: **samostatná stránka
`/tools/trophy` („Trofej“)** podle společného vzoru (docs/prompts/spolecny-vzor-peti-cest.md), **bez nového motoru** –
skládá to, co už je: generátor figury z fotky (mazlíček / postava / busta, GenerationController), styl hranatý,
podstavec s cedulkou, výška podstavce a stabilita (PedestalChanger, feature/lowpoly-style), automatické barvy
zlatá/černá/zlatá (engines.paint.auto_palette_lowpoly), cena hned, „Objednat za X Kč“.

## 1. Stránka

1. **Vstup** jedním oknem, tři rovnocenné cesty vedle sebe: **fotka** (osoba, zvíře → dnešní generátor), **hotová
   figura** (galerie: míč, pohár, hvězda, medaile, **jízdní kolo**, **běžec**; Roman: „+ kolo, běžec a uvidíme“) a
   **vlastní model** (STL/3MF/OBJ, i z Printables). Hotové figury jsou naše modely v repu (OpenSCAD nebo STL ve
   `resources/trophy/`), vodotěsné, s plochou spodní stranou; běžec a kolo jako stylizovaná silueta/plastika, ne
   tenké dráty (min. tloušťka 2,5 mm při 100 mm výšky).
2. **Dlaždice** v pořadí: styl (hladký / hranatý), velikost (výška figury, posuvník), podstavec (typy dneška + výška
   + stabilita), **nápis** (1. řádek, 2. řádek, strana), barvy (figura / podstavec / nápis, výchozí zlatá–černá–zlatá).
3. **Série se jmény**: pole „Kolik kusů a jaká jména“ – textarea, jeden řádek = jeden kus (jméno, volitelně za
   středníkem druhý řádek: „Jan Novák; Hráč sezóny“). Prázdné = N stejných kusů (počet). Náhled ukazuje první kus,
   pod ním seznam jmen s kontrolou délky (jméno se musí vejít na cedulku – stejné měřítko písma jako PedestalChanger,
   příliš dlouhé označit hned, ne po objednání). Max 50 kusů na zakázku.
4. **Cena hned** pod dlaždicemi a jedno tlačítko „Objednat za X Kč“ (viz §2), lišta na telefonu.

## 2. Cena (Roman 2. 12.: „od 2 ks se cena spočítá podle výpočtu a sleva se uvede jako rozdíl fixu a výpočtu, víme
že výpočet je většinou nižší, pokud by nebyl, tak cenu pošleme individuálně“)

- **1 kus**: pevné pásmo jako u sošek (StatuePrice, statue_prices 490/690/990/1490 podle velikosti).
- **2 a více kusů**: cena = **spočítaná cena tisku** (cena před řezem, PreSliceQuote/priceFor bez StatuePrice) za
  všechny kusy. Stránka i zakázka ukážou **„Sleva za sérii: X Kč“ = pásmo × počet − spočítaná cena**.
- Když spočítaná cena **není nižší** než pásmo × počet: žádná sleva, tlačítko „Poslat poptávku“ – **individuální
  cena** (dnešní individuální doručení/poptávka v administraci: e-mail obsluze, zakázka čeká; Roman pošle cenu).
  Stránka řekne „U této série vám cenu pošleme do 1 pracovního dne“.
- Generování figury z fotky platí jako dnes (limity zdarma); u série se figura generuje **jednou**, jména jsou jen
  podstavce (PedestalChanger bez generace, pro každé jméno jeden soubor).
- V zakázce: jedna zakázka, kusy jako díly/kopie s vlastním souborem podstavce (vyber jednodušší z: zakázka po dílech
  s `part_plates` na kus, nebo N kopií s různým souborem – rozhodni po čtení OrderService/PlateLayout; víc kusů na
  jedné podložce, když se vejdou). Číslo kusu = pořadí jména, na štítku zásilky/listu obsluhy seznam jmen.

## 3. Co nestavět teď (kolo 2)

Stupňovitý sokl, sloup, dvoubarevný „mramor“, logo klubu jako reliéf na cedulce, další hotové figury podle zájmu.

## 4. Testy (`tests/Feature/TrophyTest.php`)

Stránka cs/en/es bez holých klíčů; 1 ks = pásmo; 3 ks = spočítaná cena + sleva = pásmo×3 − výpočet; výpočet ≥ pásmo×N
→ poptávka, žádná platba; série 3 jmen → 3 soubory podstavce z jedné generace (generátor volán jednou); příliš dlouhé
jméno hlášeno na stránce; hotová figura (míč) jde do zakázky bez generátoru; vlastní model jde do zakázky.
Testy na realistických rozměrech (podstavec 60–130 mm, figura 80–200 mm), ne kostka 20 mm.

## 5. Kdo a jak

Stavba: session b8 (zná figuru, podstavec, hranatý styl). Větev `feature/trophy` z origin/main. Nenasazovat;
nasazuje koordinátor na Romanovo „nasaď“. Zkušební tisk série jen na Romanovo slovo.
