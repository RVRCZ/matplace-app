<?php

// Stránka pro dotazy „3d mapa města k tisku“ a „3d model domu / obce k tisku“ (docs/AP.md §1, §5; docs/W.md §10–11). 'heading' = H1 stránky, 'h1' = nadpis obsahu pod nástrojem.
return [
    'title' => '3D mapa místa k tisku: přesný model obce, města i krajiny',
    'heading' => '3D mapa místa, obce nebo města k tisku',
    'description' => 'Zadáte adresu, obec nebo město a máte 3D model k tisku: v Česku dům po domu podle měření ČÚZK se střechami, stromy a terénem, jinde město z OpenStreetMap nebo reliéf krajiny.',
    'h1' => 'Tři druhy mapy: přesný model místa, město a krajina',
    'intro' => [
        'Přesný model místa je nový druh mapy pro Česko: zadáte adresu, ulici nebo obec a dostanete výřez 150 m až 1 km tak, jak ho změřil stát. Výšky jsou z leteckého laserového skenování Českého úřadu zeměměřického a katastrálního (digitální model povrchu DMP 1G a terénu DMR 5G, bod po půl metru), půdorysy domů z registru RÚIAN, cesty a voda ze ZABAGED®. Každý dům má střechu podle změřených výšek (sedlovou, valbovou nebo rovnou), stromy stojí tam, kde opravdu rostou, a terén má skutečný sklon. Návrh vidíte v barvách podle skutečnosti: tráva, pole a zpevněné plochy, cesty, voda, střechy ve čtyřech barvách a stromy. Tiskne se jako jedno těleso naplocho bez podpěr; kdo má vícebarevnou tiskárnu, stáhne si projekt 3MF s tělesy podle barev. Na desce 180 mm vychází okno 250 m v měřítku asi 1 : 1 400 a rodinný dům má kolem 7 mm. Větší území jde složit z dílů: celá zastavěná část obce nebo obdélník až 4 × 4 díly, všechny ve stejném měřítku a na stejné výšce, takže k sobě přesně sedí.',
        'Město a krajina zůstávají a fungují po celém světě. Město má budovy s výškami z OpenStreetMap (kde výška chybí, platí ta, kterou zadáte), ulice podle druhu, řeky a rybníky zapuštěné do podkladu, železnici a parky; rozsah 500 m až 2 km, styly Hladká a Miniatura, tři barvy nad sebou, které zvládne každá tiskárna s výměnou filamentu. Krajina je reliéf z výškových dat Mapzen s rozlišením kolem 30 m a nastavitelným převýšením, 2 až 20 km. Žádná umělá inteligence nic neodhaduje: všechny tři druhy se staví z dat a na mapě je jejich zdroj. Před stavbou vidíte náhled oblasti shora, u přesného modelu letecký snímek. Cenu tisku u nás ukáže kalkulace o krok dál podle skutečné hmotnosti a času; návrh a soubory STL a 3MF jsou zdarma. Bez účtu uděláte tři mapy denně, s účtem dvacet.',
    ],
    'steps' => [
        ['name' => 'Zadejte místo', 'text' => 'Adresu s číslem popisným, ulici, obec, město nebo památku; nebo souřadnice. Vyberte, které místo myslíte, a zvolte druh: přesný model místa (Česko, 150 m až 1 km), město (500 m až 2 km) nebo krajinu (2 až 20 km).'],
        ['name' => 'Prohlédněte si náhled a nastavte mapu', 'text' => 'U přesného modelu vidíte letecký snímek výřezu; klepnutím posunete střed. Zvolte desku 180, 250 nebo 350 mm, převýšení terénu a název na přední hraně. U města a krajiny náhled ukazuje budovy, silnice, vodu a zeleň a volíte styl, rám a výšky.'],
        ['name' => 'Jedno okno, nebo mapa z dílů', 'text' => 'Jedno okno je jeden model na jednu desku. Celá obec z dílů rozdělí zastavěnou část obce na desky se společnou výškou; obdélník z dílů si složíte sami až do 4 × 4. Na snímku vidíte, které díly vzniknou a jak velká bude složená mapa.'],
        ['name' => 'Vytvořte model a tiskněte nebo stáhněte', 'text' => 'Model se staví na serveru: jedno okno zhruba do půl minuty, deset dílů kolem tří minut. Pak ho vidíte v barvách ze všech stran, s rozměry a měřítkem. Tisk u nás objednáte o krok dál, STL a barevný projekt 3MF stáhnete zdarma.'],
    ],
    'faq' => [
        ['q' => 'Odkud jsou data přesného modelu a jak jsou přesná?', 'a' => 'Z otevřených dat Českého úřadu zeměměřického a katastrálního: výšky povrchu a terénu z leteckého laserového skenování (DMP 1G, DMR 5G) v síti po půl metru, půdorysy budov z RÚIAN, cesty, voda a lesy ze ZABAGED®, snímek z Ortofota ČR. Model ukazuje tvar střech, stromy a svahy; komíny, vikýře a ploty jsou pod rozlišením měření i trysky. Měření je několik let staré, takže nová stavba v něm může chybět.'],
        ['q' => 'Funguje přesný model i mimo Česko?', 'a' => 'Ne, měření ČÚZK pokrývá jen Česko. Pro místo jinde se postaví město z OpenStreetMap: budovy jako hranoly s výškami, ulice a voda. Krajina funguje po celém světě.'],
        ['q' => 'Jak velké území se vejde a jak se skládá mapa z dílů?', 'a' => 'Jedno okno má 150 m až 1 km; na desce 180 mm je 250 m v měřítku asi 1 : 1 400. Větší území se rozdělí na díly po 150, 250 nebo 500 m, nejvýš 16 dílů v jedné mapě. Díly mají stejné měřítko, stejnou nulovou výšku a rovné hrany, takže se pokládají těsně k sobě nebo slepí; zespodu má každý zapuštěné označení sloupce a řady (např. B3). Každý díl je samostatný výtisk a samostatná objednávka.'],
        ['q' => 'V kolika barvách se mapa tiskne?', 'a' => 'Přesný model místa je jedno těleso a tiskne se jednou barvou naplocho bez podpěr; barvy v návrhu ukazují, co je zem, cesta, voda, dům a strom. Pro vícebarevnou tiskárnu je ke stažení projekt 3MF s tělesy podle barev. Město má tři barvy nad sebou (podklad, silnice, budovy): dvě výměny filamentu ve výšce, které naše farma udělá sama a projekt 3MF je má v sobě.'],
        ['q' => 'Můžu nahrát snímek mapy?', 'a' => 'Ne. Z obrázku by se dalo jen hádat; z adresy nebo názvu místa dostanete změřené domy a cesty. Když místo nenajdeme, zadejte souřadnice.'],
        ['q' => 'Smím model prodávat?', 'a' => 'Ano, když uvedete zdroj dat. Mapy míst v Česku stavíme z otevřených dat Českého úřadu zeměměřického a katastrálního (© ČÚZK, licence CC BY 4.0). Město je z OpenStreetMap pod licencí ODbL: uveďte „© přispěvatelé OpenStreetMap“. Výšková data Mapzen jsou volně k použití.'],
        ['q' => 'Kolik map můžu udělat?', 'a' => 'Mapové služby jsou veřejné, proto bez účtu tři mapy denně, s účtem dvacet. Mapa z dílů se počítá jako jedna. Náhled oblasti se do limitu nepočítá.'],
    ],
    'examples' => [
        'Město 500 m na desce 150 mm, styl Hladká: budovy podle výšek, hlavní ulice, potok s rybníkem, železnice a rám s názvem.',
        'Totéž místo ve stylu Miniatura: zaoblené budovy o půl vyšší, širší ulice, park zapuštěný do podkladu.',
        'Krajina 5 km s kopcem uprostřed, převýšení 2×, na desce 150 mm.',
    ],
];
