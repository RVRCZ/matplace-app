<?php

// Stránka pro dotaz „klíčenka s QR kódem“ (docs/AP.md §1). 'heading' = H1 stránky, 'h1' = nadpis obsahu pod nástrojem.
return [
    'title' => 'Klíčenka s QR kódem a logem, 3D tisk, model zdarma',
    'heading' => 'Klíčenka s logem a QR kódem',
    'description' => 'Nahrajete logo a vložíte odkaz. Vpředu bude logo ve vystouplých barvách, vzadu hladký QR kód, který telefon přečte. Tisk u nás, nebo model zdarma.',
    'h1' => 'Jak klíčenka s QR kódem vzniká a jak zajistit, aby šel kód přečíst',
    'intro' => [
        'Nástroj spojí dvě věci do jedné klíčenky: na přední straně je logo, obrázek nebo jméno, na zadní QR kód s adresou webu nebo krátkým textem. Barvy loga vystupují jedna nad druhou, každá výchozí o 0,6 mm výš. Kód je naopak zarovno s povrchem, takže je zadní strana hladká. Klíčenka je široká 36 až 80 mm, silná 2,4 až 6 mm bez loga a má tvar visačky nebo zaobleného čtverce s očkem uprostřed nahoře. Nástroj hlídá velikost kódu: jedno pole musí mít aspoň 0,9 mm, jinak napíše, kolik znaků se vejde nebo o kolik klíčenku rozšířit. Upozorní také, když jsou si barva kódu a barva klíčenky příliš podobné.',
        'Příklad z kontrolního řezání (26. 12. 2026, PLA): klíčenka s naším logem, 50 × 58 × 4,4 mm, má pole kódu 1,4 mm, čtyři filamenty a tiskne se zhruba 35 minut i s výměnami. Tiskne se kódem dolů a bez podpěr. Dvě barvy v jedné vrstvě jsou jen v prvních 0,6 mm, kde leží kód; nad ním má každá vrstva jednu barvu, takže tiskárna mění filament jen několikrát. Potřebuje tiskárnu, která mění filament sama. Na farmě tiskneme nejvýš čtyři barvy v jednom kusu; kód proto může mít stejnou barvu jako některá z barev loga.',
    ],
    'steps' => [
        ['name' => 'Vložte odkaz', 'text' => 'Zvolíte, zda kód otevře web, nebo ukáže text. Kratší adresa znamená větší pole kódu a snazší čtení. Pod náhledem vidíte, jak velké jedno pole je.'],
        ['name' => 'Nahrajte logo, nebo napište jméno', 'text' => 'Nejlépe vyjde kresba s několika plnými barvami v PNG, JPG, WebP nebo SVG. Pod logo můžete přidat nápis do 24 znaků, nebo použít jen nápis bez obrázku.'],
        ['name' => 'Nastavte velikost a barvy', 'text' => 'Upravíte šířku, tloušťku a otvor očka; kolem očka může být kroužek v jedné z barev loga. Barvu klíčenky, kódu i každé barvy loga změníte klepnutím na její kolečko, pořadí barev šipkami.'],
        ['name' => 'Zkontrolujte obě strany a objednejte', 'text' => 'Tlačítky „Logo“ a „QR kód“ nad náhledem klíčenku otočíte. Pak pokračujete na cenu tisku, nebo si model stáhnete zdarma.'],
    ],
    'faq' => [
        ['q' => 'Přečte telefon kód na každé klíčence?', 'a' => 'Potřebuje dost velká pole a kontrast. Nejjistější je tmavý kód na světlém podkladu; u tmavé klíčenky dostane kód světlou plochu. Před větší zakázkou nechte vytisknout jeden kus a kód na něm vyzkoušejte.'],
        ['q' => 'Jde odkaz po vytištění změnit?', 'a' => 'Ne, kód je součástí výtisku. Pokud se cíl může měnit, vložte adresu na vlastní doméně, kterou umíte přesměrovat.'],
        ['q' => 'Jak dlouhý odkaz se vejde?', 'a' => 'Záleží na šířce klíčenky. Když je odkaz pro zvolenou šířku dlouhý, nástroj napíše, kolik znaků se vejde nebo kolik milimetrů šířky je potřeba.'],
        ['q' => 'Co potřebuji k tisku doma?', 'a' => 'Tiskárnu, která mění filament sama (AMS, MMU, ACE), a tolik cívek, kolik má klíčenka barev. Projekt ke stažení má barvy už přiřazené. Kód leží v první vrstvě ve dvou barvách, ruční výměna v jedné výšce na něj nestačí.'],
        ['q' => 'Jaký kroužek se do očka vejde?', 'a' => 'Výchozí otvor má 5 mm a stačí na běžný kroužek na klíče; nastavit ho lze od 3 do 8 mm. Kroužek není součástí výtisku.'],
    ],
    'examples' => [
        'Klíčenka s logem matplace široká 50 mm: čtyři filamenty, kód v tmavě zelené barvě loga.',
        'Modrá klíčenka s tlapkou a jménem Rex, na zadní straně odkaz na web.',
        'Klíčenka se jménem Jana bez obrázku, bílá písmena na modré.',
    ],
];
