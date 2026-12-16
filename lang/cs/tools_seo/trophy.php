<?php

return [
    'title' => 'Trofej na zakázku: figura na podstavci se jménem (3D tisk)',
    'description' => 'Trofej z fotky, hotové figury (míč, pohár, kolo, běžec) nebo vašeho modelu na podstavci s cedulkou. I série se jmény, cenu vidíte hned.',
    'h1' => 'Trofej na zakázku s podstavcem a jménem',
    'intro' => [
        'Nástroj složí trofej: figura stojí na podstavci s cedulkou a jménem. Figuru vezmeme z fotky osoby nebo zvířete, z našich hotových figur (míč, pohár, hvězda, medaile, jízdní kolo, běžec) nebo z vašeho modelu. Hranatý styl je zlatý na černém podstavci, nápis zlatý.',
        \App\Domain\Farm\ProductPrice::enabled() ? 'Pro sérii zadejte každé jméno na samostatný řádek. Na podstavci může být i věnování. Celou sadu objednáte najednou.' : 'Potřebujete víc kusů? Napište jména pod sebe, jeden řádek je jeden kus, za středníkem druhý řádek. Figura se vytvoří jednou, každé jméno je jen jiný podstavec. Jeden kus i každý kus série má pevnou cenu podle výšky figury. Když je figura vyšší, než ceník pokrývá, cenu série pošleme individuálně do jednoho pracovního dne.',
    ],
    'steps' => [
        ['name' => 'Vyberte figuru', 'text' => 'Nahrajte fotku, vyberte hotovou figuru, nebo nahrajte vlastní model.'],
        ['name' => 'Nastavte styl a velikost', 'text' => 'Hranatý nebo hladký styl a výška figury od 80 do 200 mm.'],
        ['name' => 'Zvolte podstavec', 'text' => 'Podstavec s cedulkou, kulatý, hranatý, šestiúhelník nebo sloupek, i jeho výšku.'],
        ['name' => 'Napište nápis', 'text' => 'První a druhý řádek na cedulku. Stránka hned ukáže, jestli se jméno vejde.'],
        ['name' => 'Objednejte', 'text' => 'Cena je vidět pod nastavením. Série se jmény se objedná a zaplatí najednou, s jednou dopravou.'],
    ],
    'faq' => [
        ['q' => 'Kolik trofej stojí?', 'a' => \App\Domain\Farm\ProductPrice::enabled() ? 'Cenu trofeje včetně podstavce uvidíte u modelu. U sady zobrazíme celkovou cenu i průměr za kus. Doprava se počítá zvlášť.' : 'Jeden kus i každý kus série má pevnou cenu podle výšky figury: :trophy_tiers (za kus, bez dopravy).'],
        ['q' => 'Kolik kusů najednou?', 'a' => 'Nejvýš 50 kusů se jmény v jedné sérii.'],
        ['q' => 'Jaké barvy trofej má?', 'a' => 'Zlatá figura, černý podstavec a zlatý nápis. Barvy se nastaví samy.'],
        ['q' => 'Co když je jméno dlouhé?', 'a' => 'Stránka ho označí červeně hned a objednávku zablokuje, dokud ho nezkrátíte.'],
        ['q' => 'Mohu nahrát vlastní model?', 'a' => 'Ano, soubor STL, 3MF nebo OBJ, třeba z Printables.'],
    ],
    'examples' => [],
];
