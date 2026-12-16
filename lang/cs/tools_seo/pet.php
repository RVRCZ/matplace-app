<?php

return [
    'title' => 'Soška psa nebo kočky z fotky (figurka na míru)',
    // H1 stránky na dotaz „soška psa z fotky“ (docs/AP.md §15); 'h1' zůstává nadpisem obsahu pod nástrojem
    'heading' => 'Soška psa nebo kočky z fotky',
    'description' => 'Z fotky psa nebo kočky 3D soška (figurka) za pár minut. Tři styly, podstavec se jménem, kontrola tenkých nohou. Tisk u nás, nebo stažení zdarma.',
    'h1' => 'Soška mazlíčka z fotky',
    'intro' => [
        'Nástroj udělá z fotky psa, kočky nebo jiného zvířete 3D sošku k vytištění. Vyberete ze tří stylů: realistická zachová proporce a srst, miniatura na stůl má nohy, ocas a uši zesílené jako z modelíny, kreslená má velkou hlavu a zaoblené tvary. Soška vždy stojí na podstavci, na který můžete nechat napsat jméno.',
        'U zvířat se při tisku nejčastěji lámou tenké nohy a ocas. Proto hotovou sošku změříme a řekneme vám, jak silné je její nejtenčí místo. Když je pod 2,5 mm, poradíme jiný styl nebo větší velikost. Soška vznikne obvykle za 1 až 3 minuty. Cenu tisku vidíte v kalkulaci před objednáním. Tisk objednáte u nás, nebo si model zdarma stáhnete pro svou tiskárnu. Fotku mažeme hned po vytvoření sošky.',
    ],
    'steps' => [
        ['name' => 'Nahrajte fotku mazlíčka', 'text' => 'Jedno zvíře, celé tělo včetně nohou a ocasu, z boku nebo zešikma, klidný postoj a jednobarevné pozadí. Fotky z druhého boku a zezadu jsou nepovinné.'],
        ['name' => 'Vyberte styl', 'text' => 'Realistická, miniatura na stůl, nebo kreslená. U miniatury zvolíte, kolik materiálu přidat.'],
        ['name' => 'Zvolte velikost a podstavec', 'text' => 'Velikost nastavíte od 30 do 250 mm. Podstavec je oválný, kulatý, nebo vyšší sokl se jmenovkou. Jméno mazlíčka je nepovinné.'],
        ['name' => 'Vytvořte sošku', 'text' => 'Zaškrtněte souhlas a klepněte na „Vytvořit sošku“. Trvá to 1 až 3 minuty, mezitím můžete odejít a vrátit se odkazem z adresního řádku.'],
        ['name' => 'Zkontrolujte ji a objednejte tisk', 'text' => 'Sošku si otočíte a uvidíte její nejtenčí místo. Podstavec a jméno změníte bez nového generování. Pak objednáte tisk, nebo model stáhnete.'],
    ],
    'faq' => [
        ['q' => 'Jaká fotka je nejlepší?', 'a' => 'Celé zvíře z boku nebo z tříčtvrtečního úhlu, focené z jeho výšky, v klidu vsedě nebo ve stoje, před jednobarevným pozadím. Na fotce nemá být člověk, ruka držící zvíře by se stala součástí sošky. Vodítko a obojek nevadí.'],
        ['q' => 'Jak dlouho to trvá?', 'a' => 'Obvykle 1 až 3 minuty, kreslená soška asi o minutu déle. Stránku můžete zavřít a vrátit se odkazem, který se po spuštění objeví v adresním řádku.'],
        ['q' => 'Kolik to stojí?', 'a' => \App\Domain\Farm\ProductPrice::enabled() ? 'Vytvoření sošky je zdarma v denním limitu (:guest bez účtu, :account s účtem). U hotového modelu uvidíte cenu výtisku podle velikosti a počtu kusů. Doprava se počítá zvlášť. Model si můžete zdarma stáhnout.' : 'Vytvoření sošky je zdarma v denním limitu (:guest bez účtu, :account s účtem). Platíte až tisk, který má pevnou cenu podle velikosti včetně modelu na míru: :statue_tiers (za kus, bez dopravy). Model si můžete zdarma stáhnout.'],
        ['q' => 'Jak velká může soška být?', 'a' => 'Od 30 do 250 mm v nejdelším rozměru včetně podstavce. Menší soška má tenčí nohy a ocas, proto u malých velikostí doporučujeme miniaturu nebo kreslený styl.'],
        ['q' => 'Co když má soška tenké nohy nebo ocas?', 'a' => 'Stránka ukáže, kolik milimetrů má nejtenčí místo. Pod 2,5 mm se při tisku snadno zlomí. Pomůže miniatura na stůl, která nohy, ocas a uši zesílí, kreslený styl, nebo větší velikost.'],
        ['q' => 'Co se stane s mou fotkou?', 'a' => 'Fotka jde jen k našemu dodavateli generování modelů (Tripo) a hned po vytvoření sošky ji mažeme. U kreslené sošky mažeme i překreslený obrázek. Sošku vidí jen ten, kdo má odkaz.'],
    ],
    'examples' => [],
];
