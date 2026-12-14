@php
    // a tool's page brings its own title, description and content from lang/<locale>/tools_seo/<tool>.php
    $toolSeo = ! empty($tool) ? \App\Support\ToolSeo::texts($tool) : null;
    $title = $toolSeo ? $toolSeo['title'].' · matplace' : ($title ?? 'matplace');
    // a search result shows about 60 characters: the brand stays in the title only while the whole fits (App\Support\PageTitle, docs/AP.md §15)
    $title = empty($titleFull) ? \App\Support\PageTitle::fit($title) : $title;
    $description = $toolSeo['description'] ?? ($description ?? __('app.subline'));
    // a tool switched off for the public, opened by an admin (App\Http\Middleware\ToolGate): said on the page, kept out of search engines
    $hiddenTool = request()->attributes->get('hidden_tool');
    $noindex = ! empty($noindex) || $hiddenTool || \App\Support\Locales::noindex() || ! config('seo.indexable', true);
    // a page that stays reachable but is not for search engines ("noindex, follow": the inspiration catalogue without a text of its own)
    $robots = $robots ?? null;
    $canonical = $canonical ?? \App\Support\Locales::canonical();
    $alternates = $noindex ? [] : \App\Support\Locales::alternates();
    // where the page stands, from the home page down: [[name, address], …] without the home page itself. A tool's page
    // stands under the list of the tools (its own line above the heading says the same: Nástroje · the tool).
    $crumbs = $crumbs ?? ($toolSeo && ! in_array($tool, ['calc'], true) && \Illuminate\Support\Facades\Route::has('tools')
        ? [[__('tools.title'), route('tools')], [__('tools.'.$tool.'.title'), $canonical ?? url()->current()]] : []);
    $ogImage = $ogImage ?? ($toolSeo ? \App\Http\Controllers\OgController::url('tool', str_replace('_', '-', $tool)) : \App\Http\Controllers\OgController::url('site', 'home'));
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <meta property="og:image" content="{{ $ogImage }}">
    @if(str_contains((string) $ogImage, '/og/'))<meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">@endif
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:type" content="{{ $ogType ?? 'website' }}">
    <meta property="og:site_name" content="matplace">
    <meta property="og:locale" content="{{ ['cs' => 'cs_CZ', 'en' => 'en_GB', 'es' => 'es_ES'][app()->getLocale()] ?? 'cs_CZ' }}">
    @if($canonical)<meta property="og:url" content="{{ $canonical }}">@endif
    <meta name="twitter:card" content="summary_large_image">
    @if($noindex)
        <meta name="robots" content="noindex, nofollow">
    @elseif($robots)
        <meta name="robots" content="{{ $robots }}">
    @elseif($canonical)
        <link rel="canonical" href="{{ $canonical }}">
    @endif
    @foreach($alternates as $l => $href)
        <link rel="alternate" hreflang="{{ $l }}" href="{{ $href }}">
    @endforeach
    @if($alternates)
        <link rel="alternate" hreflang="x-default" href="{{ $alternates[\App\Support\Locales::DEFAULT] }}">
    @endif
    @if(config('seo.google_site_verification'))<meta name="google-site-verification" content="{{ config('seo.google_site_verification') }}">@endif
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- amounts are printed by scripts the same way the server prints them (resources/js/site/money.ts) --}}
    <script>window.MP_MONEY = {{ \Illuminate\Support\Js::from(\App\Support\Currency::forScripts()) }};</script>
    @include('partials.measure')
    {{-- the text font starts with the page, not after the stylesheet asked for it (docs/AH.md §11) --}}
    <link rel="preload" href="/fonts/InterLatin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="alternate" type="application/rss+xml" title="{{ __('site.feed.title') }}" href="{{ route('feed') }}">
    <link rel="alternate icon" href="/favicon.ico" sizes="any">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    @vite(['resources/css/app.css', 'resources/js/app.ts'])
    @if($toolSeo)
        @if($toolSeo['steps'])<x-jsonld :data="\App\Support\Schema::howTo($toolSeo['h1'], $toolSeo['howto_description'] ?? $toolSeo['description'], $toolSeo['steps'], \App\Support\ToolSeo::url($tool), array_column(\App\Support\ToolSeo::examples($tool), 'url'))" />@endif
        {{-- one FAQPage: the tool's questions and, on a landing page, "before you order" (only what the page shows) --}}
        @php $faqAll = array_merge($toolSeo['faq'], \App\Support\LandingPage::order($tool)); @endphp
        @if($faqAll)<x-jsonld :data="\App\Support\Schema::faq($faqAll)" />@endif
    @endif
    @if($crumbs && ! $noindex)<x-jsonld :data="\App\Support\Schema::breadcrumbs(array_merge([['matplace', route('home')]], $crumbs))" />@endif
    @stack('head')
</head>
<body class="min-h-full bg-page text-ink antialiased">
    @include('partials.icons')
    {{-- a thumb's header (audit 10/2026, bod 4): every target at least 44 px high; on a phone one row with Tools and
         the account, the rest (price from a file, language, currency) in a quiet menu, so the first screen keeps its height --}}
    @php
        $languages = \App\Support\Locales::switcher();
        // a closed farm (PricesShown, docs/AL.md §23.9): a visitor who is not an admin sees no price, so no currency to pick and no
        // "Price from a file" in the menu (the calculator stays at its address: the home page and the downloads open it)
        $pricesShown = \App\Support\PricesShown::forVisitor();
        $currencyOpen = ! \App\Support\Currency::locked() && $pricesShown;
        $showModels = \App\Models\DesignerModel::enoughToShow();
    @endphp
    <header class="border-b border-slate-200 bg-white">
        <div class="mx-auto flex {{ empty($wide) ? 'max-w-6xl' : 'max-w-[1600px]' }} items-center justify-between gap-2 px-4 py-1 sm:py-2">
            <a href="{{ route('home') }}" class="-ml-1 flex min-h-11 shrink-0 items-center px-1" aria-label="matplace"><img src="/img/logo-header.webp" alt="matplace" width="299" height="180" class="h-9 w-auto max-[350px]:h-7 sm:h-12" fetchpriority="high"></a>
            <nav id="site-nav" class="flex min-w-0 items-center justify-end text-sm text-slate-600 sm:gap-x-1" aria-label="{{ __('nav.main') }}">
                {{-- the designers' catalogue leads the menu only once it has something to show (Z.md N7: it opened on "no model yet") --}}
                @if($showModels)
                <a href="{{ route('models.index') }}" class="nav-link max-sm:hidden">{{ __('models.nav') }}</a>
                @endif
                <a href="{{ route('tools') }}" class="nav-link">{{ __('footer.tools') }}</a>
                @if($pricesShown)<a href="{{ route('home') }}#router-file" class="nav-link max-sm:hidden">{{ __('nav.price') }}</a>@endif
                @auth
                    {{-- a field salesperson's offers (docs/W.md section 17); nobody else sees the link --}}
                    @if(auth()->user()->canSell())<a href="{{ route('sales.offers.index') }}" class="nav-link font-medium" data-sales-nav>{{ __('sales.nav') }}</a>@endif
                    <a href="{{ route('account') }}" class="nav-link font-medium">{{ __('nav.account') }}</a>
                    {{-- signing out is reachable from every page, not only from the bottom of the account --}}
                    <form method="post" action="{{ route('logout') }}" class="max-sm:hidden">@csrf<button type="submit" class="nav-link">{{ __('auth.logout') }}</button></form>
                @else
                    <a href="{{ route('login') }}" rel="nofollow" class="nav-link font-medium">{{ __('nav.login') }}</a>
                @endauth
                <details id="site-menu" class="relative {{ $languages || $currencyOpen ? '' : 'sm:hidden' }}" data-menu>
                    <summary class="nav-link cursor-pointer list-none gap-1 text-xs text-muted [&::-webkit-details-marker]:hidden" aria-label="{{ strtoupper(app()->getLocale()) }}@if($currencyOpen) · {{ \App\Support\Money::symbol(\App\Support\Currency::current()) }}@endif — {{ __('nav.menu') }}">
                        <x-icon name="menu" class="h-5 w-5 text-ink sm:hidden" />
                        <span class="uppercase">{{ app()->getLocale() }}</span>@if($currencyOpen)<span aria-hidden="true">·</span><span>{{ \App\Support\Money::symbol(\App\Support\Currency::current()) }}</span>@endif
                        <x-icon name="chevron-down" class="h-3.5 w-3.5 max-sm:hidden" />
                    </summary>
                    <div class="absolute right-0 top-full z-50 mt-1 w-64 max-w-[calc(100vw-2rem)] rounded-xl border border-line bg-white p-2 text-sm text-ink shadow-sm">
                        {{-- what the phone's row has no room for --}}
                        <div class="border-b border-line pb-1 sm:hidden">
                            @if($pricesShown)<a href="{{ route('home') }}#router-file" class="nav-link w-full">{{ __('nav.price') }}</a>@endif
                            @if($showModels)<a href="{{ route('models.index') }}" class="nav-link w-full">{{ __('models.nav') }}</a>@endif
                            @auth<form method="post" action="{{ route('logout') }}">@csrf<button type="submit" class="nav-link w-full">{{ __('auth.logout') }}</button></form>@endauth
                        </div>
                        @if($languages)
                            <div class="px-2 pt-2 text-xs font-semibold text-muted">{{ __('site.language') }}</div>
                            <div class="grid grid-cols-3 gap-1 p-1" aria-label="{{ __('site.language') }}">
                                @foreach($languages as $l => $href)
                                    <a href="{{ $href }}" hreflang="{{ $l }}" lang="{{ $l }}" title="{{ __('site.languages.'.$l) }}" @if(app()->getLocale() === $l) aria-current="true" @endif class="flex min-h-11 items-center justify-center rounded-lg px-1 {{ app()->getLocale() === $l ? 'bg-ink text-white' : 'hover:bg-slate-100' }}">{{ __('site.languages.'.$l) }}</a>
                                @endforeach
                            </div>
                        @endif
                        {{-- prices in crowns or euros; gone once the account has a currency of its own (the first payment fixes it) --}}
                        @if($currencyOpen)
                            <div class="px-2 pt-2 text-xs font-semibold text-muted">{{ __('site.currency') }}</div>
                            <form method="post" action="{{ route('currency') }}" class="grid grid-cols-2 gap-1 p-1" aria-label="{{ __('site.currency') }}">
                                @csrf
                                @foreach(\App\Support\Money::CURRENCIES as $code)
                                    <button type="submit" name="currency" value="{{ $code }}" title="{{ __('site.currencies.'.$code) }}" @if(\App\Support\Currency::current() === $code) aria-current="true" @endif class="flex min-h-11 items-center justify-center rounded-lg px-1 {{ \App\Support\Currency::current() === $code ? 'bg-ink text-white' : 'hover:bg-slate-100' }}">{{ \App\Support\Money::symbol($code) }} · {{ $code }}</button>
                                @endforeach
                            </form>
                        @endif
                    </div>
                </details>
            </nav>
        </div>
    </header>
    @if($hiddenTool)
        <div id="tool-hidden-bar" class="bg-warn-soft px-4 py-2 text-center text-sm text-warn" role="status">
            <x-icon name="eye" class="mr-1 h-4 w-4" />{{ __('tools.admin.bar') }}
            <a href="{{ route('admin.tools.index') }}#tool-{{ $hiddenTool }}" class="font-semibold underline">{{ __('tools.admin.bar.link') }}</a>
        </div>
    @endif

    {{-- a tool's page takes the width of the screen: the viewer is the main thing on it --}}
    <main class="mx-auto {{ empty($wide) ? 'max-w-6xl' : 'max-w-[1600px]' }} px-4 pb-16 pt-{{ empty($wide) ? '6' : '4' }}">
        @yield('content')
        @if(($tool ?? null) === 'calc')
            @include('partials.banners')
        @endif
        @if($toolSeo)
            @include('tools._content', ['tool' => $tool, 'seo' => $toolSeo])
        @endif
    </main>

    <footer class="border-t border-slate-200 bg-white">
        <div class="mx-auto max-w-6xl px-4 py-6 text-center text-sm text-slate-500">
            {{ \App\Support\NextStep::text('footer.promise') }}
            @include('partials.footer_make')
            <nav class="mt-2 flex flex-wrap items-center justify-center gap-x-5" aria-label="{{ __('site.footer.about_nav') }}">
                @foreach(['about', 'contact', 'faq'] as $page)
                    @if(\Illuminate\Support\Facades\Lang::has('pages.'.$page.'.title'))<a href="{{ route('pages.'.$page) }}" class="inline-flex min-h-11 min-w-11 items-center justify-center underline hover:text-slate-900">{{ __('site.footer.'.$page) }}</a>@endif
                @endforeach
                <a href="{{ route('materials') }}" class="inline-flex min-h-11 min-w-11 items-center justify-center underline hover:text-slate-900">{{ __('site.materials.title') }}</a>
                <a href="{{ route('catalog.index') }}" class="inline-flex min-h-11 min-w-11 items-center justify-center underline hover:text-slate-900">{{ __('models.inspiration.title') }}</a>
                @if(\App\Http\Controllers\CollectionPageController::has(app()->getLocale()))<a href="{{ route('collections.index') }}" class="inline-flex min-h-11 min-w-11 items-center justify-center underline hover:text-slate-900">{{ __('site.collections.title') }}</a>@endif
                @if(in_array(app()->getLocale(), \App\Http\Controllers\BlogController::languages(), true))<a href="{{ route('blog.index') }}" class="inline-flex min-h-11 min-w-11 items-center justify-center underline hover:text-slate-900">{{ __('site.blog.title') }}</a>@endif
                <a href="{{ route('embed') }}" class="inline-flex min-h-11 min-w-11 items-center justify-center underline hover:text-slate-900">{{ __('embed.footer_link') }}</a>
                <a href="{{ route('feed') }}" class="inline-flex min-h-11 min-w-11 items-center justify-center underline hover:text-slate-900">{{ __('site.footer.rss') }}</a>
                <a href="{{ config('youtube.channel_url') }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center gap-1.5 hover:text-slate-900">
                    {{-- YouTube icon, as the brand guidelines allow for linking to a channel --}}
                    <svg viewBox="0 0 28 20" class="h-4 w-auto" aria-hidden="true"><path fill="#FF0000" d="M27.4 3.1A3.5 3.5 0 0 0 24.9.6C22.7 0 14 0 14 0S5.3 0 3.1.6A3.5 3.5 0 0 0 .6 3.1C0 5.3 0 10 0 10s0 4.7.6 6.9a3.5 3.5 0 0 0 2.5 2.5C5.3 20 14 20 14 20s8.7 0 10.9-.6a3.5 3.5 0 0 0 2.5-2.5c.6-2.2.6-6.9.6-6.9s0-4.7-.6-6.9Z"/><path fill="#FFF" d="m11.2 14.3 7.3-4.3-7.3-4.3v8.6Z"/></svg>
                    <span class="underline">{{ __('privacy.footer.youtube') }}</span>
                </a>
            </nav>
            <nav class="flex flex-wrap items-center justify-center gap-x-4 text-xs" aria-label="{{ __('privacy.title') }}">
                <a href="{{ route('privacy') }}" class="inline-flex min-h-11 min-w-11 items-center justify-center underline hover:text-slate-900">{{ __('privacy.footer.privacy') }}</a>
                <a href="{{ route('farm.terms') }}" class="inline-flex min-h-11 min-w-11 items-center justify-center underline hover:text-slate-900">{{ __('privacy.footer.terms') }}</a>
                @foreach(['business_terms', 'terms', 'complaints', 'cookies'] as $page)
                    @if(\Illuminate\Support\Facades\Lang::has('pages.'.$page.'.title'))<a href="{{ route('pages.'.$page) }}" class="inline-flex min-h-11 min-w-11 items-center justify-center underline hover:text-slate-900">{{ __('site.footer.'.$page) }}</a>@endif
                @endforeach
                <button type="button" class="inline-flex min-h-11 min-w-11 items-center justify-center underline hover:text-slate-900" data-consent-open>{{ __('site.consent.change') }}</button>
            </nav>
        </div>
    </footer>
    @include('partials.consent')
    @include('partials.lightbox')
</body>
</html>
