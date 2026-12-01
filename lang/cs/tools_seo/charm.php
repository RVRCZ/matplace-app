<?php

// Stránka pro dotaz „přívěsek z obrázku“ (docs/AP.md §12). 'heading' = H1 stránky, 'h1' = nadpis obsahu pod nástrojem.
return [
    'title' => 'Klíčenka z obrázku nebo se jménem, 3D tisk, STL zdarma',
    'heading' => 'Klíčenka a přívěsek z obrázku nebo jména pro 3D tisk: na klíče, tašku i batoh',
    'description' => 'Z obrázku, loga nebo jména vznikne klíčenka v barvách filamentů s očkem nahoře. Přidáte text i na zadní stranu. Tisk u nás, nebo STL zdarma.',
    'h1' => 'Jak klíčenka vzniká, kam dát očko a kolik stojí',
    'intro' => [
        'Nástroj vytvoří z obrázku nebo jména klíčenku, přívěsek na tašku, batoh, jezdec zipu nebo jmenovku na dárek. Stránka se otevře s obrázkem: klíčenka kopíruje jeho obrys. Přepnete-li na „Se jménem“, vznikne destička se jménem, a na zadní stranu (u obrázku i jména jen tam) přidáte text, logo nebo reliéf z fotky. Nahrajete PNG, JPG, WebP či SVG, vyberete motiv z knihovny, nebo napíšete jméno jedním ze třiceti písem; oddělené kousky písma nástroj spojí můstkem, aby přívěsek držel pohromadě. Pozadí zmizí samo a obrázek se převede na 1 až 8 barev filamentů, které máme na farmě skladem. Přívěsek kopíruje obrys obrázku, nebo je to kruh či obdélník, široký 20 až 120 mm a silný 2 až 6 mm, s okrajem kolem obrázku do 3 mm. Očko je výchozí nahoře nad těžištěm, aby klíčenka visela rovně; posuvníkem nebo tažením v náhledu ho posunete kamkoli po obrysu a nastavíte mu otvor 2 až 6 mm a stěnu 1,5 až 3 mm. Kroužek není součástí výtisku. Barvy leží jedna na druhé, každá o 0,6 mm výš, pokud to nezměníte.',
        'Příklad z kalkulace na produkci (28. 10. 2026, PLA): veselý duch z knihovny široký 45 mm, 3 mm silný, má 3 g a tiskne se 7 minut (kalkulace /c/mca5ddgfzctt); jméno Ela psacím písmem široké 60 mm má 3,7 g a tiskne se 12 minut (kalkulace /c/gmfsgcpwmjl8). Víc kusů stejného návrhu zadáte jako počet kusů a cena za kus klesne; přívěsky s různými jmény jsou různé návrhy. Na farmě vytiskneme až čtyři barvy najednou, podklad a tři další; cívku každé barvy potvrdíte při objednávce. STL, ZIP s jedním STL pro každou barvu i projekt pro slicer si stáhnete zdarma a bez registrace.',
    ],
    'steps' => [
        ['name' => 'Nahrajte obrázek nebo napište jméno', 'text' => 'Obrázek nahrajete, vyberete z knihovny, nebo použijete některý z dříve nahraných. Místo obrázku můžete napsat jméno či krátký text na jeden nebo dva řádky.'],
        ['name' => 'Dolaďte obrys a barvy', 'text' => 'Posuvník od 0 do 100 určuje, kolik pozadí zmizí; hrany lze vyhladit až o 1 mm. Zvolíte počet barev, v okně barev každé přiřadíte filament a případně dvě barvy sloučíte v jednu.'],
        ['name' => 'Nastavte velikost a očko', 'text' => 'Zadáte šířku, tloušťku a okraj kolem obrázku do 3 mm, případně zkosenou hranu. Očko je nahoře, aby klíčenka visela rovně; chytíte ho v náhledu a přetáhnete tam, odkud má viset, tlačítkem „Nahoře“ ho vrátíte.'],
        ['name' => 'Objednejte tisk, nebo stáhněte', 'text' => 'Vedle náhledu vidíte rozměry, přesnou cenu a dobu tisku ukáže kalkulace po „Pokračovat“. Model si také zdarma a bez registrace stáhnete jako STL, ZIP s jedním STL pro každou barvu nebo projekt pro slicer.'],
    ],
    'faq' => [
        ['q' => 'Můžu místo obrázku použít jen jméno?', 'a' => 'Ano. Napíšete jeden nebo dva řádky a vyberete jedno ze třiceti písem, od tučných bezpatkových po psaná rukou. Oddělené kousky nástroj spojí malým můstkem, aby přívěsek držel pohromadě, a upozorní na to.'],
        ['q' => 'Kam můžu dát očko a co do něj navléknout?', 'a' => 'Výchozí je nahoře nad těžištěm, aby klíčenka visela rovně. Posunete ho kamkoli na obrys: posuvníkem, nebo tažením přímo ve 3D náhledu. Otvor má 2 až 6 mm, výchozí jsou 3 mm, stěna kroužku 1,5 až 3 mm. Do otvoru 3 mm projde běžný kroužek na klíče i karabinka na batoh; kroužek ani karabinka nejsou součástí výtisku.'],
        ['q' => 'Jak velký otvor potřebuje kroužek na klíče?', 'a' => 'Na běžný kroužek o průměru 25 až 30 mm stačí otvor 4 až 5 mm; na karabinu nebo tlustší kroužek ho zvětšete až na 6 mm. Kroužek není součástí výtisku.'],
        ['q' => 'Mohu na klíčenku dát i text, nebo telefon na zadní stranu?', 'a' => 'Ano. V kroku „Zdobení“ přidáte text, logo nebo reliéf z fotky. Přední strana patří obrázku nebo jménu, proto se u nich zdobení klade na zadní; na destičku bez jména a obrázku i na přední.'],
        ['q' => 'Jak se barvy tisknou?', 'a' => 'Barvy leží nad sebou, každá o 0,4 až 1,2 mm výš. Každá vrstva je tak z jednoho filamentu a stačí ho ve správné výšce vyměnit; projekt pro OrcaSlicer, Bambu Studio i PrusaSlicer výměny obsahuje. Barvy zarovno s povrchem a lem ve vlastní barvě vyžadují tiskárnu, která mění filament sama (AMS, MMU, ACE).'],
        ['q' => 'Z čeho se přívěsek tiskne a vydrží na klíčích?', 'a' => 'Doporučujeme PLA; tiskne se naplocho, lícem nahoru a bez podpěr. Tloušťka 3 mm a stěna očka 2 mm vydrží klíče v kapse, na tenké motivy pod 0,8 mm nástroj upozorní. Pro přívěsek, který se bude zahřívat, například v autě na slunci, je vhodnější PETG.'],
    ],
    'examples' => [
        'Veselý duch široký 45 mm, bílý s tmavýma očima a růžovými tvářemi: 3 g, 7 minut.',
        'Usměvavá žlutá hvězda široká 50 mm, očko na cípu.',
        'Klíčenka se jménem Ela psacím písmem na destičce, šířka 60 mm, očko nahoře.',
    ],
];
