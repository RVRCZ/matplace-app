<?php

return [
    'title' => 'Zásady ochrany osobních údajů',
    'effective' => 'Platné od 29. září 2026 · matplace s.r.o.',
    'footer' => ['privacy' => 'Ochrana osobních údajů', 'terms' => 'Podmínky tiskové farmy', 'youtube' => 'Náš YouTube kanál'],

    'sections' => [
        [
            'h' => '1. Správce osobních údajů',
            'p' => ['Správcem osobních údajů je společnost matplace s.r.o., IČO 22499008, se sídlem Rybná 716/24, Staré Město, 110 00 Praha 1, zapsaná v obchodním rejstříku vedeném Městským soudem v Praze pod sp. zn. C 417491 (dále jen „my“). Kontakt: info@matplace.com.'],
        ],
        [
            'h' => '2. Jaké údaje zpracováváme',
            'li' => [
                'Údaje o účtu – jméno, e-mail, telefon, adresa (pokud je vyplníte), propojení účtu Google nebo Facebook.',
                'Nahrané soubory a zadání – 3D modely, fotky a textové popisy, ze kterých počítáme cenu nebo generujeme model.',
                'Souhlas s použitím fotky – u přihlášeného zákazníka si pamatujeme datum, kdy jste ho udělili, abychom se neptali u každého modelu znovu. Odvoláte ho tlačítkem „změnit“ u souhlasu na stránce busty nebo mazlíčka.',
                'Údaje o zakázkách – zvolený materiál, barva, cena, způsob převzetí, doručovací adresa, stav tisku.',
                'Záznam tisku – snímky z kamery v tiskárně a z nich sestavené časosběrné video. Zachycují jen tiskovou podložku a vytištěný předmět; u modelu z fotky video zobrazuje i fotku, podle které model vznikl (viz bod 5).',
                'Platební údaje – zpracovává výhradně platební brána Stripe; my ukládáme jen identifikátor a stav platby a zůstatek kreditu.',
                'Údaje partnerského programu – jen pokud se do něj zapojíte: váš kód, údaje k výplatě provize, které sami uvedete (například číslo účtu), počty kliknutí na váš odkaz bez IP adres a přehled provizí.',
                'E-mail k modelu z fotky – když si model necháte poslat odkazem e-mailem („Uložte si model“), uložíme si adresu, model, k němuž patří, a zda jste si přáli jednu připomínku. Připomínku pošleme jen se zaškrtnutím; odkaz „Nepřeji si další e-maily“ v e-mailu ji zruší.',
                'Kontakt pro oznámení o modelu z fotky – když nám při vytváření modelu necháte e-mail nebo telefon („Nechcete čekat?“), pošleme vám na něj odkaz na hotový model, nebo zprávu, že se model nepodařilo vytvořit, a nejvýše jednu nabídku s cenou tisku a odkazem na objednávku. Nic dalšího na něj neposíláme.',
                'Rozhovor s poradkyní Maty – na stránce sošky mazlíčka a její objednávky odpovídá umělá inteligence. Ukládáme text vašich zpráv, její odpovědi, tlačítka, která jste stiskli, a stav stránky (zvolená velikost, cena, barva, doprava). Fotku Maty nevidí a neukládá. E-mail ukládáme jen tehdy, když ho sami vyplníte u „Nechat dotaz pro Matplace“.',
                'Technické údaje – IP adresa, typ prohlížeče, čas přístupu, nezbytné cookies.',
            ],
        ],
        [
            'h' => '3. Proč údaje zpracováváme',
            'li' => [
                'Výpočet ceny, tisk a předání zakázky, správa účtu a kreditu – plnění smlouvy (čl. 6 odst. 1 písm. b) GDPR).',
                'Účetní a daňové povinnosti – zákonná povinnost (čl. 6 odst. 1 písm. c) GDPR).',
                'Zabezpečení služby a ochrana před zneužitím – oprávněný zájem (čl. 6 odst. 1 písm. f) GDPR).',
                'Krátké uchování přední fotky pro model z fotky (nejdéle 14 dní), abychom zjistili, proč model nevyšel nebo proč kontrola fotku odmítla – váš souhlas udělený u fotky (čl. 6 odst. 1 písm. a) GDPR). Fotku vidí jen provozovatel, nikomu ji nepředáváme a neučíme na ní umělou inteligenci.',
                'Zveřejnění časosběrného videa na YouTube – oprávněný zájem na představení naší výroby (čl. 6 odst. 1 písm. f) GDPR), proti kterému můžete kdykoli vznést námitku na stránce zakázky; výtisky podle fotografií jen s vaším výslovným souhlasem (čl. 6 odst. 1 písm. a) GDPR), viz bod 5.',
            ],
        ],
        [
            'h' => '4. Komu údaje předáváme',
            'p' => ['Údaje neprodáváme. Předáváme je jen v nezbytném rozsahu těmto zpracovatelům:'],
            'li' => [
                'Stripe, Inc. – platby kartou při dobití kreditu (stripe.com/privacy).',
                'Anthropic, PBC – rozpoznání předmětu na fotce, kontrola nahraných fotek a odpovědi poradkyně Maty (anthropic.com/privacy).',
                'Google (Gemini, ai.google.dev) – úprava fotky před stavbou modelu: postava nebo zvíře bez pozadí a dokreslení části, která je mimo záběr; jen když model z fotky vytváříte. Fotku posíláme jen k této úpravě.',
                'Tripo (VAST, tripo3d.ai) a Meshy (meshy.ai) – generování 3D modelu z fotky nebo textu, jen když tuto funkci použijete. Fotku jim posíláme jen k vytvoření modelu a zpracovávají ji mimo EU.',
                'Google LLC (YouTube) – časosběrná videa, s jejichž zveřejněním jste souhlasili.',
                'Google Ireland Ltd. (Google Analytics) a Meta Platforms Ireland Ltd. (Meta pixel) – měření návštěvnosti a reklamy, jen pokud jste to povolili v cookie liště.',
                'Packeta s.r.o. (Zásilkovna) – jméno, adresa nebo výdejní místo, e-mail a telefon pro doručení zásilky.',
                'Hetzner Online GmbH – hosting, servery v EU.',
                'Dopravci – jen jméno, adresa a telefon pro doručení zásilky.',
            ],
        ],
        [
            'h' => '5. Videa z tisku a YouTube API Services',
            'p' => [
                'Každý tisk na naší farmě natáčí kamera v tiskárně a z jejích snímků sestavíme krátké časosběrné video. Video vidíte na stránce své zakázky. U modelu vytvořeného z fotky (busta, figurka) uchováme přední fotku nejdéle 24 hodin u vytvořeného modelu a při objednání její kopii u zakázky, jen pro tato videa, po dobu 14 dní uchování snímků z tisku; pak ji smažeme. Ve vašem videu je fotka vždy, ve videu zveřejněném na YouTube jen s vaším souhlasem.',
                'Políčko pro zveřejnění videa je při objednání vždy prázdné. Jen s vaším souhlasem nahrajeme video na náš kanál „Matplace – 3D“ na YouTube jako soukromé. Zveřejníme ho až po kontrole naším týmem. K nahrávání používáme YouTube API Services. Na YouTube posíláme jen samotné video a jeho název a popis (materiál, barva, typ tiskárny, doba tisku); vaše jméno, e-mail ani nahrané soubory ne. U zakázky si ukládáme jen identifikátor videa na YouTube a jeho stav.',
                'Zveřejnění můžete kdykoli odmítnout nebo souhlas odvolat na stránce zakázky, i když už je video na YouTube. Video pak z YouTube automaticky smažeme. O smazání můžete požádat i e-mailem na info@matplace.com.',
                'Naše aplikace nepřistupuje k vašemu účtu Google ani YouTube a nečte žádné vaše údaje z YouTube. Přístup k YouTube API používá jen náš tým pro náš vlastní kanál.',
                'Sledováním videí na YouTube souhlasíte s podmínkami služby YouTube (https://www.youtube.com/t/terms). Na zpracování údajů společností Google se vztahují Zásady ochrany soukromí Google (https://policies.google.com/privacy). Přístup aplikací ke svému účtu Google můžete kdykoli zkontrolovat a odebrat na https://myaccount.google.com/permissions.',
            ],
        ],
        [
            'h' => '6. Předávání mimo EU',
            'p' => ['Stripe, Anthropic a Google sídlí v USA, Tripo a Meshy mimo EU. Předávání probíhá na základě standardních smluvních doložek Evropské komise nebo jiného mechanismu podle kapitoly V GDPR.'],
        ],
        [
            'h' => '7. Jak dlouho údaje uchováváme',
            'li' => [
                'Účet – po dobu jeho trvání; po zrušení do 30 dnů smažeme nebo anonymizujeme.',
                'Zakázky a platby – 5 let od dokončení (účetní a daňové předpisy), doklady podle zákona až 10 let.',
                'Fotky ze zadání na úvodní stránce a z návrhu náhradního dílu uchováváme pro další úpravy 30 dní. Pracovní kopie pro návrh dílu mažeme po zpracování. Ostatní fotky pro rozpoznání a generování uchováváme nejdéle jeden den a soubory bez objednávky 30 dní.',
                'Fotky pro 3D modely (busta, figurka, mazlíček) – boční fotky a obrázek, který z fotky vznikne před stavbou modelu, mažeme hned po vytvoření modelu; přední fotku tak, jak jste ji poslali, uchováváme nejdéle 14 dní (i odmítnutou), aby šlo zjistit, proč model nevyšel, a pak ji smažeme; když model objednáte k tisku, zůstane její kopie 14 dní u zakázky pro video z vašeho tisku a pak ji smažeme. Hotový model vidí jen ten, kdo má odkaz; návštěvníkům bez účtu ho po 30 dnech mažeme.',
                'Časosběrná videa – u zakázky po dobu trvání účtu (kopie přední fotky u modelu z fotky jen 14 dní, viz bod 5); na YouTube do odmítnutí zveřejnění, odvolání souhlasu nebo do našeho smazání.',
                'E-mail k modelu z fotky – 180 dní; po tu dobu model nesmažeme, ani když není objednaný. Odhlášením už nic dalšího neposíláme.',
                'Kontakt pro oznámení o modelu z fotky – smažeme ho po odeslání nabídky, jinak nejpozději 14 dní po vytvoření modelu; když se model nepodaří, hned po odeslání zprávy.',
                'Texty zadané do nástrojů pro tvorbu modelu (přání k fotce, popis, nápis na podstavec) a důvod, proč jsme fotku nebo přání odmítli – 90 dní, abychom mohli službu zlepšovat. Přední fotku k nim uchováváme jen 14 dní (viz výše).',
                'Rozhovory s poradkyní Maty – 90 dní, abychom mohli stránku a její odpovědi zlepšovat; potom je mažeme.',
                'Technické záznamy – nejvýše 12 měsíců.',
                'Údaje partnerského programu – po dobu vaší účasti; záznamy o vyplacených provizích 5 let (účetní a daňové předpisy).',
            ],
        ],
        [
            'h' => '8. Vaše práva',
            'p' => ['Máte právo na přístup ke svým údajům, jejich opravu, výmaz, omezení zpracování, přenositelnost, právo vznést námitku, právo kdykoli odvolat souhlas a právo podat stížnost u Úřadu pro ochranu osobních údajů (uoou.gov.cz). Žádosti posílejte na info@matplace.com, odpovíme do 30 dnů.'],
        ],
        [
            'h' => '9. Smazání účtu a údajů',
            'p' => ['Účet smažete sami v profilu (Můj účet → Profil → Smazání účtu). Nebo napište z e-mailu svého účtu na info@matplace.com s předmětem „Smazání účtu“. Do 30 dnů smažeme nebo anonymizujeme profil, kontaktní údaje, nahrané soubory, propojení s Google/Facebook a smažeme i vaše videa z YouTube. Doklady, které musíme ze zákona uchovat, zůstanou v účetnictví anonymizované vůči vašemu profilu.'],
        ],
        [
            'h' => '10. Cookies a zabezpečení',
            'p' => ['Bez vašeho souhlasu používáme jen nezbytné cookies pro přihlášení, ochranu formulářů a zapamatování voleb. Google Analytics a Meta pixel načteme až poté, co je povolíte v cookie liště; volbu můžete kdykoli změnit odkazem „Nastavení cookies“ v patičce. Vlastní statistiku návštěvnosti vedeme na svém serveru bez dalších cookies. Přenos je šifrovaný (TLS), hesla ukládáme jako jednosměrný hash, čísla karet nikdy nevidíme.'],
        ],
        [
            'h' => '11. Změny zásad',
            'p' => ['O podstatných změnách vás budeme informovat na webu nebo e-mailem nejméně 14 dní předem.'],
        ],
    ],
];
