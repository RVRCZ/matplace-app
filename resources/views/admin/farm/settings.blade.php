@extends('layouts.app', ['title' => __('farm.admin.nav.settings').' · admin', 'noindex' => true])

@php
    $czk = \App\Support\Money::symbol('CZK');   // the farm's rates are defined in crowns
    $in = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal';
    $lb = 'block text-xs font-semibold text-slate-600';
    $json = fn ($v) => json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $num = fn (string $key, string $label, string $step = '1') => ['key' => $key, 'label' => $label, 'step' => $step];
    $groups = [
        'Cena (bez DPH, pokud není uvedeno jinak)' => [
            $num('hourly_rate', 'Hodinová sazba ('.$czk.'/h)', '0.01'), $num('fixed_fee', 'Fixní poplatek za zakázku', '0.01'), $num('min_price', 'Minimální cena zakázky', '0.01'),
            $num('vat_percent', 'DPH (%) – 0 = neplátce', '0.1'), $num('rounding', 'Zaokrouhlení nahoru na násobek (0 = haléře)', '0.01'),
        ],
        'Limity' => [
            $num('max_upload_mb', 'Max. velikost souboru (MB)'), $num('daily_slices_per_user', 'Výpočtů na uživatele za den (0 = bez limitu)'),
            $num('min_model_mm', 'Nejmenší díl (mm)', '0.1'), $num('bed_margin_mm', 'Volný okraj podložky (mm)', '0.1'),
        ],
        'Provoz' => [
            $num('changeover_minutes', 'Výměna mezi tisky pro odhad fronty (min)'), $num('offline_after_seconds', 'Offline po (s) bez heartbeatu'),
            $num('topup_min', 'Nejmenší dobití ('.$czk.')'), $num('topup_max', 'Největší dobití ('.$czk.')'),
            $num('generation_price', 'Generování modelu nad denní limit ('.$czk.' z kreditu, 0 = nelze)', '0.01'),
        ],
    ];
@endphp

@section('content')
@include('admin.farm.nav')

<form method="post" action="{{ route('admin.farm.settings.save') }}" class="mt-4 space-y-4">
    @csrf
    {{-- the state of the whole service, one choice of three (App\Domain\Farm\FarmState, docs/AL.md §23); `farm_open` is written with it --}}
    @php
        $farmState = old('farm_state', \App\Domain\Farm\FarmState::current());
        $pauseNote = (array) ($settings['farm_pause_note'] ?? []);
        $states = [
            'open' => ['Otevřeno', 'Běžný provoz: ceny, objednávky a tisk jako vždy.'],
            'paused' => ['Odstávka', 'Krátká pauza kvůli úpravám a opravám. Ceny zůstávají, objednat a zaplatit jde. Místo slibů rychlosti web říká „Farma má teď odstávku. Tisk začne nejdřív …“. Zaplacené zakázky zákazníků čekají ve frontě a žádná se nespustí, dokud nepřepnete na Otevřeno; vaše zkušební zakázky a tisky farmy se tisknou dál.'],
            'closed' => ['Zavřeno', 'Delší přestávka. Tlačítko „VYTISKNOUT“, ceny tisku a texty o tisku u nás zmizí, nové zakázky nejdou založit; nástroje, náhled a stažení modelu zůstávají. Vy jako administrátor objednáte dál. Zaplacené zakázky zákazníků, které už ve frontě čekají, čekají dál stejně jako při Odstávce a spustí se, až přepnete na Otevřeno; tisk, který už běží, doběhne a vaše zkušební zakázky a tisky farmy se tisknou dál.'],
        ];
    @endphp
    <section id="farm-state" class="rounded-2xl border-2 border-amber-300 bg-amber-50 p-4">
        <h2 class="font-bold">Stav farmy</h2>
        <div class="mt-2 grid gap-3 text-sm sm:grid-cols-3">
            @foreach($states as $value => [$name, $what])
                <label class="flex items-start gap-2 rounded-xl border border-amber-200 bg-white p-3"><input type="radio" name="farm_state" value="{{ $value }}" @checked($farmState === $value) class="mt-1 h-4 w-4 accent-action"><span><strong>{{ $name }}</strong><br><span class="text-xs text-slate-600">{{ $what }}</span></span></label>
            @endforeach
        </div>
        <div class="mt-3 grid gap-3 sm:grid-cols-4">
            <label class="{{ $lb }}">Odstávka: tisk začne nejdřív (nepovinné; bez data web říká „jakmile farmu znovu spustíme“)<input type="date" name="farm_pause_until" value="{{ old('farm_pause_until', $settings['farm_pause_until'] ?? '') }}" class="{{ $in }}"></label>
            @foreach(['cs' => 'česky', 'en' => 'anglicky', 'es' => 'španělsky'] as $l => $lang)
                <label class="{{ $lb }}">Poznámka pro zákazníky {{ $lang }} (nepovinná, za větou o odstávce)<input name="farm_pause_note[{{ $l }}]" maxlength="300" value="{{ old('farm_pause_note.'.$l, $pauseNote[$l] ?? '') }}" class="{{ $in }}"></label>
            @endforeach
        </div>
        <p class="mt-2 text-xs text-slate-600">Poznámka se ukáže jen v jazyce, ve kterém je vyplněná; ostatní jazyky mají standardní větu. Datum, které už uplynulo, web neukazuje. Farma se sama neotevře: stav je vidět nahoře na všech stránkách správy farmy.</p>
        <p class="mt-2 text-sm font-semibold text-amber-900" data-ads-warning>Při odstávce nebo zavření zvažte pozastavení reklamy.</p>
    </section>

    @foreach($groups as $title => $fields)
        <section class="rounded-2xl border border-slate-200 bg-white p-4">
            <h2 class="font-bold">{{ $title }}</h2>
            <div class="mt-2 grid gap-3 sm:grid-cols-3">
                @foreach($fields as $f)
                    <label class="{{ $lb }}">{{ $f['label'] }}<input type="number" step="{{ $f['step'] }}" name="{{ $f['key'] }}" required value="{{ old($f['key'], $settings[$f['key']]) }}" class="{{ $in }}"></label>
                @endforeach
            </div>
        </section>
    @endforeach

    <section class="rounded-2xl border border-slate-200 bg-white p-4" id="farm-giant-settings">
        <h2 class="font-bold">Velké sochy</h2>
        <div class="mt-2 grid gap-3 sm:grid-cols-3">
            <label class="{{ $lb }}">Řezat podle podložky tiskárny
                <select name="giant_bed" class="{{ $in }}"><option value="">největší podložka farmy</option>
                    @foreach(\App\Models\FarmPrinter::where('enabled', true)->orderBy('name')->get() as $p)<option value="{{ $p->key }}" @selected(old('giant_bed', $settings['giant_bed'] ?? '') === $p->key)>{{ $p->name }} ({{ (int) $p->bed_x }} × {{ (int) $p->bed_y }} × {{ (int) $p->bed_z }})</option>@endforeach
                </select></label>
            <label class="{{ $lb }}">Záloha {{ round(100 * (float) config('farm.giant.deposit_share', 0.6)) }} % od ceny ({{ $czk }}, 0 = nikdy)<input type="number" step="1" min="0" name="giant_deposit_from" value="{{ old('giant_deposit_from', $settings['giant_deposit_from'] ?? 15000) }}" class="{{ $in }}"></label>
            <label class="{{ $lb }}">Poptávka místo ceny nad ({{ $czk }}, 0 = nikdy; nabídka {{ round(100 * (float) config('farm.giant.deposit_share', 0.6)) }} % předem, zbytek před odesláním nebo při osobním převzetí)<input type="number" step="1" min="0" name="giant_inquiry_from" value="{{ old('giant_inquiry_from', $settings['giant_inquiry_from'] ?? 3000) }}" class="{{ $in }}"></label>
        </div>
    </section>

    <section class="rounded-2xl border border-amber-200 bg-amber-50 p-4">
        <h2 class="font-bold">Přepínače webu</h2>
        <div class="mt-2 grid gap-3 text-sm">
            {{-- "Farma přijímá zakázky" (farm_open) is the state above now: Zavřeno = off --}}
            <label id="farm-public" class="flex items-start gap-2"><input type="checkbox" name="farm_public" value="1" @checked($settings['farm_public'] ?? false) class="mt-1 h-4 w-4 accent-action"><span><strong>Farma je veřejná</strong><br><span class="text-xs text-slate-600">Vypnuto: tlačítko „VYTISKNOUT“ v kalkulaci a nástrojích vidí jen administrátor.</span></span></label>
            <label class="flex items-start gap-2"><input type="checkbox" name="marketplace" value="1" @checked($settings['marketplace']) class="mt-1 h-4 w-4 accent-action"><span><strong>Tržiště tiskařů</strong><br><span class="text-xs text-slate-600">Zapnuto: ceny tiskařů v kalkulaci, poptávky „Chci to vyrobit“, nabídky, veřejné stránky a role tiskaře. Vypnuto: kalkulace ukazuje jen údaje o tisku a jedinou cenu má farma.</span></span></label>
            <label class="flex items-start gap-2"><input type="checkbox" name="video_prices" value="1" @checked($settings['video_prices']) class="mt-1 h-4 w-4 accent-action"><span><strong>Ceny ve videích</strong><br><span class="text-xs text-slate-600">Vypnuto: Short výtisku končí bez ceny, komentář a popis o ní nemluví a Short „Kolik stojí 3D tisk?“ se nestaví. Platí pro nově postavená videa; čekající přestavíte v /admin/youtube tlačítkem „Postavit znovu“, zveřejněná se nemění.</span></span></label>
            <label class="flex items-start gap-2"><input type="checkbox" name="eshop_photos_public" value="1" @checked($settings['eshop_photos_public'] ?? true) class="mt-1 h-4 w-4 accent-action"><span><strong>Fotky filamentů z e‑shopu i pro zákazníky.</strong> Barva bez vlastní fotky výtisku ukáže zákazníkům produktovou fotku z e‑shopu; vypnuto = jen v administraci, jak to bylo do 9. 11. 2026.</span></label>
        </div>
    </section>

    {{-- docs/AT.md: both OFF by default; with them off nothing of this is visible to a visitor and no price changes --}}
    <section id="farm-affiliate" class="rounded-2xl border border-amber-200 bg-amber-50 p-4">
        <h2 class="font-bold">Partneři a slevové kódy</h2>
        <div class="mt-2 grid gap-3 text-sm">
            <label class="flex items-start gap-2"><input type="checkbox" name="affiliate_enabled" value="1" @checked($settings['affiliate_enabled'] ?? false) class="mt-1 h-4 w-4 accent-action"><span><strong>Partnerský program</strong><br><span class="text-xs text-slate-600">Zapnuto: odkaz /r/KÓD počítá kliky a pamatuje si partnera, stránka programu s registrací, partnerova stránka v účtu a provize ze zaplacených zakázek. Vypnuto: odkaz jen přesměruje, nic jiného není vidět. <a href="{{ route('admin.affiliates') }}" class="underline">Partneři</a></span></span></label>
            <label class="flex items-start gap-2"><input type="checkbox" name="promo_codes_enabled" value="1" @checked($settings['promo_codes_enabled'] ?? false) class="mt-1 h-4 w-4 accent-action"><span><strong>Slevové kódy</strong><br><span class="text-xs text-slate-600">Zapnuto: na stránce zakázky je pole „Slevový kód“ a sleva se počítá v ceně tisku (ne dopravy). Vypnuto: pole není a žádná cena se nemění, ani u zakázky, na které už kód je. <a href="{{ route('admin.promo-codes') }}" class="underline">Kódy</a></span></span></label>
        </div>
        <div class="mt-3 grid gap-3 sm:grid-cols-3">
            <label class="{{ $lb }}">Provize nového partnera (% ze zakázky bez DPH)<input type="number" step="0.01" min="0" max="50" name="affiliate_percent" value="{{ old('affiliate_percent', $settings['affiliate_percent'] ?? 10) }}" class="{{ $in }}"></label>
            <label class="{{ $lb }}">Odkaz si prohlížeč pamatuje (dní)<input type="number" step="1" min="1" max="365" name="affiliate_cookie_days" value="{{ old('affiliate_cookie_days', $settings['affiliate_cookie_days'] ?? 30) }}" class="{{ $in }}"></label>
            <label class="{{ $lb }}">Výplata provizí: od částky (Kč; v eurech se počítá kurzem)<input type="number" step="1" min="0" name="affiliate_payout_min_czk" value="{{ old('affiliate_payout_min_czk', $settings['affiliate_payout_min_czk'] ?? 100) }}" class="{{ $in }}"></label>
            <label class="{{ $lb }}">Výplata provizí: den v měsíci (1–28)<input type="number" step="1" min="1" max="28" name="affiliate_payout_day" value="{{ old('affiliate_payout_day', $settings['affiliate_payout_day'] ?? 1) }}" class="{{ $in }}"></label>
        </div>
    </section>

    <section class="rounded-2xl border border-slate-200 bg-white p-4">
        <h2 class="font-bold">Ostatní</h2>
        <div class="mt-2 grid gap-3 sm:grid-cols-3">
            <label class="{{ $lb }}">Nabízené částky dobití ({{ $czk }}, oddělené čárkou)<input name="topup_amounts" required value="{{ old('topup_amounts', implode(', ', $settings['topup_amounts'])) }}" class="{{ $in }}"></label>
            <label class="{{ $lb }}">Verze podmínek<input name="terms_version" required value="{{ old('terms_version', $settings['terms_version']) }}" class="{{ $in }}"></label>
            <label class="{{ $lb }}">E-mail obsluhy (upozornění)<input type="email" name="admin_email" value="{{ old('admin_email', $settings['admin_email']) }}" class="{{ $in }}"></label>
            {{-- the owner's own address for the watch (docs/AU.md): a person wrote to info@, the server has a problem --}}
            <label class="{{ $lb }}">Můj e-mail pro hlídače (lidé v info@, potíže serveru)<input type="email" name="alert_email" value="{{ old('alert_email', $settings['alert_email'] ?? '') }}" class="{{ $in }}"></label>
            <label class="{{ $lb }}">{{ __('youtube.settings.shorts_hour') }}<input type="time" name="shorts_publish_hour" required value="{{ old('shorts_publish_hour', $settings['shorts_publish_hour']) }}" class="{{ $in }}"></label>
        </div>
        {{-- the home page's router (docs/AN.md §22): the Christmas promise and the reply time are the operator's numbers, not the code's --}}
        <div class="mt-3 grid gap-3 sm:grid-cols-3" id="farm-router">
            <label class="{{ $lb }}">Do Vánoc stihneme objednávky přijaté do (prázdné = hlavní strana o Vánocích mlčí)<input type="date" name="christmas_deadline" value="{{ old('christmas_deadline', $settings['christmas_deadline']) }}" class="{{ $in }}"></label>
            <label class="{{ $lb }}">Poptávka z rozcestníku: ozveme se do (hodin)<input type="number" name="intake_reply_hours" min="1" max="168" value="{{ old('intake_reply_hours', $settings['intake_reply_hours']) }}" class="{{ $in }}"></label>
        </div>
        {{-- what goes to that address: one mail per event of an order (OrderFlow::alertAdmin); problems also cover a printer offline or a start that failed --}}
        <div class="mt-3 flex flex-wrap items-center gap-4 text-sm" id="farm-notify">
            <span class="text-xs font-semibold text-slate-600">E-maily obsluze:</span>
            @foreach(['paid' => 'zaplaceno (nová zakázka)', 'printing' => 'tiskne se', 'done' => 'dotištěno (se snímkem z kamery)', 'problem' => 'problémy (selhání, zrušení, tiskárna offline)', 'paused' => 'pauza tiskárny (s hláškou, jeden e‑mail na pauzu)', 'inquiry' => 'poptávka z rozcestníku (fotka a popis pro modeláře)', 'partner' => 'nový partner se zaregistroval'] as $kind => $label)
                <label class="flex items-center gap-2"><input type="checkbox" name="notify_{{ $kind }}" value="1" @checked($settings['notify_'.$kind]) class="h-4 w-4 accent-action"> {{ $label }}</label>
            @endforeach
            <span class="text-xs text-slate-500">Jeden e-mail na událost; bez e-mailu obsluhy nechodí nic.</span>
        </div>
        <div class="mt-3 flex flex-wrap gap-4 text-sm">
            <label class="flex items-center gap-2"><input type="checkbox" name="require_approval" value="1" @checked($settings['require_approval']) class="h-4 w-4 accent-action"> Každou zaplacenou zakázku před tiskem ručně schválit</label>
            {{-- docs/AL.md §25: a print that ends unfinished waits for the operator; this one case may go back to the queue on its own --}}
            <label class="flex items-center gap-2" id="farm-auto-reprint"><input type="checkbox" name="auto_reprint_start" value="1" @checked($settings['auto_reprint_start']) class="h-4 w-4 accent-action"> Selhání tiskárny před první vrstvou (do 1 %): zařadit zakázku jednou znovu do fronty bez pokynu</label>
            @foreach(['packeta_point', 'packeta_home', 'letter', 'pickup', 'individual'] as $mode)
                <label class="flex items-center gap-2" id="farm-delivery-{{ $mode }}"><input type="checkbox" name="delivery_modes[]" value="{{ $mode }}" @checked(in_array($mode, $settings['delivery_modes'])) class="h-4 w-4 accent-action"> {{ __('farm.delivery.'.$mode) }}</label>
            @endforeach
            <span class="text-xs text-slate-500">Osobní odběr zapněte, až bude kde výtisky vydávat. „Domluvit individuálně“: zákazník nechá telefon a e-mail, obsluze přijde e-mail a zaplacená zakázka čeká, až ji po domluvě spustíte (Schválit k tisku). Ceny zásilek podle zemí jsou v config/farm.php (shipping).</span>
        </div>
        {{-- the letter (Shipping::LETTER): its price and what still fits one; it is switched on by its box above --}}
        @php($letter = array_merge((array) config('farm.settings.letter'), (array) $settings['letter']))
        <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4" id="farm-letter">
            @foreach(['CZK' => 'Dopis: cena (Kč)', 'EUR' => 'Dopis: cena (€)', 'max_g' => 'Dopis: nejvýš gramů s obálkou', 'packaging_g' => 'Obálka (g)', 'thickness_mm' => 'Tloušťka kusu nejvýš (mm)', 'mid_mm' => 'Kratší strana nejvýš (mm)', 'long_mm' => 'Delší strana nejvýš (mm)', 'max_copies' => 'Kusů nejvýš'] as $key => $label)
                <label class="{{ $lb }}">{{ $label }}<input type="number" step="{{ $key === 'EUR' ? '0.01' : '1' }}" min="0" name="letter[{{ $key }}]" required value="{{ old('letter.'.$key, $letter[$key] + 0) }}" class="{{ $in }}"></label>
            @endforeach
            <label class="{{ $lb }} col-span-2 sm:col-span-4">Dopis: zpáteční adresa na štítku (jeden řádek textu)<input name="letter_return" maxlength="200" value="{{ old('letter_return', $settings['letter_return']) }}" class="{{ $in }}"></label>
            <span class="col-span-2 text-xs text-slate-500 sm:col-span-4">Dopis se nabídne jen do Česka a jen zakázce, která se do něj vejde váhou i rozměry. Česká pošta bere obyčejné psaní do 50 g; rezerva je na odhad váhy.</span>
        </div>
        <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <label class="{{ $lb }}">Předvolby kvality (JSON: klíč → layer_mm; klíč = procesní profil tiskárny)<textarea name="qualities" rows="6" required class="{{ $in }} font-mono text-xs">{{ old('qualities', $json($settings['qualities'])) }}</textarea></label>
            <label class="{{ $lb }}">Předvolby pevnosti (JSON: klíč → infill %)<textarea name="strengths" rows="6" required class="{{ $in }} font-mono text-xs">{{ old('strengths', $json($settings['strengths'])) }}</textarea></label>
            @if(\App\Domain\Farm\ProductPrice::enabled())
                <p class="text-sm font-medium">Přívěsky, trofeje, mazlíčci a busty mají společný ceník podle odhadované spotřeby celé zakázky. Minimum je 49 Kč. Zákazník vidí cenu výrobku. Z následujících tří polí se nyní používá jen první pro celé postavy.</p>
                <p class="text-sm">U mazlíčků se použije nižší z ceny podle spotřeby a stropu za kus. Pak se započítá množstevní sleva. Stropy za kus jsou
                    @foreach(\App\Domain\Farm\ProductPrice::PET_CAPS as $mm => $czk)
                        {{ $loop->first ? 'do ' : '' }}{{ $mm / 10 }} cm za {{ $czk }} Kč{{ $loop->last ? '.' : ',' }}
                    @endforeach
                    Mezi velikostmi se strop mění plynule.</p>
            @endif
            <label class="{{ $lb }}">Pevné ceny sošek z fotky (JSON: [[do mm, cena Kč s DPH za kus], …]; [] = vypnuto)<textarea name="statue_prices" rows="3" required class="{{ $in }} font-mono text-xs">{{ old('statue_prices', json_encode($settings['statue_prices'])) }}</textarea></label>
            <label class="{{ $lb }}">Ceny trofejí podle výšky figury (jedna trofej i každý kus série; JSON: [[do mm výšky figury, cena Kč s DPH za kus], …]; [] = série jen na poptávku a jedna trofej má ceny sošek)<textarea name="trophy_series_prices" rows="2" required class="{{ $in }} font-mono text-xs">{{ old('trophy_series_prices', json_encode($settings['trophy_series_prices'])) }}</textarea></label>
            <label class="{{ $lb }}">Pásma klíčenek a přívěsků z obrázku (JSON: [[do mm nejdelší strany, cena Kč s DPH za kus], …]; prázdné = bez pásem, cena se počítá jako dosud)<textarea name="charm_prices" rows="3" placeholder="[[40, …], [60, …], [80, …]]" class="{{ $in }} font-mono text-xs">{{ old('charm_prices', $settings['charm_prices'] ? json_encode($settings['charm_prices']) : '') }}</textarea></label>
        </div>
    </section>

    <button class="btn-primary">Uložit</button>
</form>
@endsection
