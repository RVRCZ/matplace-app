# Nástroj „Řetěz“ (zlatý bling řetěz přes hlavu) – první z „dalších tools“ (Roman, 1. 12. 2026: „Ano. To bude super blbost“)

Fotka od Romana: masivní zlatý kubánský řetěz přes hlavu (články ~50 × 35 mm, ~70 cm, kostýmní). Nástroj v rodině
přívěsků (klíčenka, přívěsek) podle společného vzoru docs/prompts/spolecny-vzor-peti-cest.md. Začít až po pěti
cestách (nebo na Romanovo slovo dřív).

## Co zákazník volí (dlaždice v pořadí vzoru)

1. **Tvar článku:** kubánský (zploštělý zkroucený, jako na fotce), kulatý (oválný drát), plochý (kotevní).
2. **Velikost:** šířka článku 20–60 mm (tloušťka drátu z ní, ~0,28 šířky), délka řetězu v cm nebo počet článků;
   předvolby „přes hlavu 70 cm“, „na krk 50 cm“, „na zápěstí 20 cm“, „klíčenka 10 cm“.
3. **Zapínání:** bez (přes hlavu, uzavřený), rozpojitelný článek (dva půlčlánky na zacvaknutí), karabinka (tištěná).
4. **Barva:** zlatý silk PLA jako výchozí, jinak z cívek.

## Jak se tiskne

- **Print in place na jedné desce:** články naplocho, do sebe zaklesnuté, hadovité (serpentinové) rozložení, aby se
  70 cm vešlo na 250 × 250 mm (Kobra S1) i 420 × 420 (Kobra 3 Max); mezera mezi články 0,4–0,5 mm (nastavení
  `chain.gap_mm`, doladit zkušebním tiskem), hrany článků pod 45° → bez podpěr. Kubánský článek: zploštělý a stočený,
  položený tak, aby ležel nejširší plochou na desce.
- Delší řetěz než deska: po dílech, spojený rozpojitelným článkem; nástroj to rozdělí sám a řekne kolik desek.
- Orientace a rozložení jako u ostatních nástrojů (PlateLayout, docs/AL.md), cena z gramů a času (po nasazení ceny
  před řezem z odhadu). Odhad: řetěz z fotky ~150–250 g, 6–10 h.

## Co ověřit zkušebním tiskem dřív, než se stránka pustí ven

- Tři články kubánského tvaru, mezera 0,4 / 0,5 mm, zlatý silk na Kobře S1: nespečou se? nerozsypou se během tisku?
  drží tvar naplocho? Jeden tisk ~1 h. Teprve pak hodnota `gap_mm` do nastavení.
- Fotka a Shorts hotového řetězu na krku (video studio) – nástroj je ze všech nejvíc „do videa“.

## Technika (návrh)

- Generátor v engines/python (mesh): článek jako parametrický torus/stadion profilu s rotací a zploštěním, pole
  článků střídavě otočených o 90° kolem osy řetězu (naplocho/na výšku) nebo kubánsky zploštělých; serpentina;
  kontrola průniků a mezer; výstup STL + části pro barvy nejsou potřeba (jedna barva).
- Stránka nástroje podle vzoru busty: okno (bez fotky, jen volby), náhled, dlaždice, cena hned, „Objednat za X Kč“.
- Texty cs/en/es, SEO vstupní stránka „zlatý řetěz z 3D tisku“ (párty, karneval, silvestr, rapová oslava).
- Odhad práce: 2 dny včetně zkušebního tisku.
