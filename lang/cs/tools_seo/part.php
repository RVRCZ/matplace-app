<?php

return [
    'title' => 'Náhradní díl na míru z fotky nebo popisu (3D tisk)',
    'description' => 'Nahrajte fotku náhradního dílu a napište, co to je. Umělá inteligence navrhne model s přesnými rozměry, každý rozměr doladíte posuvníkem a díl si objednáte.',
    'h1' => 'Náhradní díl na míru z fotky nebo popisu',
    'intro' => [
        'Nástroj navrhne technický díl: ozubené kolo, konzolu, krytku, distanční kroužek nebo redukci. Stačí fotka dílu, fotka místa, kam patří, nebo fotka vedle pravítka, a věta o tom, co to je. Umělá inteligence se zeptá jen na dva nebo tři rozměry, bez kterých to nejde, a každý z nich předvyplní odhadem z fotek. Vy ho jen potvrdíte nebo přepíšete.',
        'Výsledek je parametrický model s přesnými rozměry. Každý rozměr má posuvník i číselné pole, díl se po změně sám překreslí a hned vidíte orientační cenu tisku. Odhad z fotky je jen odhad: rozměry, na kterých stojí pasování, před objednáním změřte posuvným měřítkem. Fotky po návrhu ze serveru mažeme.',
    ],
    'steps' => [
        ['name' => 'Přidejte fotky a větu', 'text' => 'Nahrajte až tři fotky: samotný díl, místo, kam patří, a díl vedle pravítka. Každá je nepovinná, stačí jedna. Napište, co to je a kam to patří.'],
        ['name' => 'Potvrďte rozměry', 'text' => 'Ukážeme dva nebo tři rozměry, na kterých díl stojí, každý s odhadem z fotek. Potvrďte je, nebo přepište na změřené hodnoty.'],
        ['name' => 'Nechte díl navrhnout', 'text' => 'Klepněte na „Navrhnout díl“. Návrh trvá chvíli, pak se model otevře v náhledu.'],
        ['name' => 'Doladěte rozměry a barvu', 'text' => 'Každý rozměr posuňte posuvníkem nebo ho napište číslem. Vyberte barvu a případně napište slovy, co změnit.'],
        ['name' => 'Přejděte k tisku', 'text' => 'Tlačítko vás rovnou odvede k objednávce, kde vidíte přesnou cenu dřív, než cokoli zaplatíte.'],
    ],
    'faq' => [
        ['q' => 'Jaké díly nástroj navrhne?', 'a' => 'Jednoduché technické díly, které jde popsat rozměry: ozubená kola, konzole, krytky, víčka, distanční kroužky, redukce a podobně. Když je celá věc moc velká, navrhne tisknutelnou část, třeba rukojeť nebo botku.'],
        ['q' => 'Co nástroj neumí?', 'a' => 'Nenavrhne díl podle výkresu s tolerancemi, závit podle normy ani díl, který musí nést velkou zátěž. Plastové ozubené kolo do převodovky vrtačky dlouho nevydrží, nástroj to k návrhu napíše.'],
        ['q' => 'Bude díl přesně pasovat?', 'a' => 'To nikdo nezaručí. Rozměry z fotky jsou odhad s odchylkou několika procent. Ty, na kterých stojí pasování, před objednáním změřte posuvným měřítkem a v panelu je přepište.'],
        ['q' => 'Kolik stojí tisk dílu?', 'a' => 'Pod náhledem vidíte rozpětí ceny podle objemu dílu, materiálu a počtu kusů. Přesnou cenu ukáže další stránka, než cokoli zaplatíte. Návrh dílu je zdarma, počet návrhů zdarma je omezený.'],
        ['q' => 'Co když se díl navrhnout nepodaří?', 'a' => 'Stránka to řekne hned. Můžete nahrát vlastní model, nebo nechat e-mail a napíšeme vám, až se to podaří. Nic vám za to neúčtujeme.'],
        ['q' => 'Co se stane s mými fotkami?', 'a' => 'Použijeme je jen k návrhu dílu. Kopie, se kterou návrh pracuje, se po návrhu smaže, další kopii k případným úpravám slovy držíme nejvýš 30 dní.'],
    ],
    'examples' => [],
];
