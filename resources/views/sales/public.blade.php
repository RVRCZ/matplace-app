{{-- The recipient's page of a salesperson's offer (docs/W.md section 17): behind an unguessable token, never indexed. The model in 3D
     once built (the picture until then), what it shows, the price as it was sent, "Máme zájem" (a message, the invoice details) and
     "Zatím ne". No payment: invoice. --}}
@extends('layouts.app', ['title' => __('sales.public.title', ['place' => $offer->municipality]).' · matplace', 'noindex' => true])

@section('content')
<div class="mx-auto max-w-3xl" id="sales-public">
    <h1 class="text-2xl font-extrabold">{{ __('sales.public.title', ['place' => $offer->municipality]) }}</h1>
    <p class="mt-1 text-sm text-muted">{{ __('sales.public.from', ['name' => $seller?->name ?? 'matplace']) }}@if($validUntil) · {{ __('sales.mail.valid', ['date' => $validUntil]) }}@endif</p>
    @include('partials.flash')
    @if($offer->expired())
        <p class="note-warn mt-3 text-sm">{{ __('sales.public.expired', ['date' => $validUntil]) }}</p>
    @endif

    <section class="mt-4">
        @if($model)
            <canvas data-offer-stl="{{ $model }}" data-groups="{{ json_encode($groups) }}" data-design="{{ json_encode($design) }}" class="block aspect-square w-full rounded-xl border border-line bg-white sm:aspect-[4/3]" aria-label="{{ __('sales.public.viewer') }}"></canvas>
            <p class="hint mt-1 !text-xs">{{ __('sales.form.viewer.hint') }}</p>
        @elseif($picture)
            <img src="{{ $picture }}" alt="{{ __('sales.mail.picture_alt', ['place' => $offer->place_name]) }}" class="block w-full rounded-xl border border-line bg-white">
        @endif
        @if($building)<p class="hint mt-1 text-sm">{{ __('sales.public.building') }}</p>@endif
    </section>

    <section class="card mt-4 space-y-2 p-4 text-sm">
        <p><strong>{{ __('sales.facts.what') }}</strong> {{ $area }} {{ __('sales.facts.shows') }}</p>
        <p><strong>{{ __('sales.facts.size') }}</strong> {{ $size }}@if($scale), {{ __('sales.facts.scale', ['s' => $scale]) }}@endif</p>
        <table class="mt-2 w-full">
            <tbody>
                @foreach($priceRows as [$label, $amount])
                    <tr class="border-t border-line"><td class="py-1.5">{{ $label }}</td><td class="py-1.5 text-right whitespace-nowrap">{{ $amount }}</td></tr>
                @endforeach
                <tr class="border-t border-line font-semibold"><td class="py-1.5">{{ __('sales.price.net') }}</td><td class="py-1.5 text-right whitespace-nowrap">{{ $net }}</td></tr>
                <tr class="border-t border-line"><td class="py-1.5">{{ __('sales.price.vat', ['pct' => $vatPercent]) }}</td><td class="py-1.5 text-right whitespace-nowrap">{{ $vat }}</td></tr>
                <tr class="border-t border-line text-base font-bold"><td class="py-1.5">{{ __('sales.price.gross') }}</td><td class="py-1.5 text-right whitespace-nowrap" data-gross>{{ $gross }}</td></tr>
            </tbody>
        </table>
        @if($vatNote)<p class="text-muted">{{ $vatNote }}</p>@endif
        @if($delivery)<p>{{ __('sales.mail.delivery', ['text' => $delivery]) }}</p>@endif
    </section>

    @if($offer->status === \App\Models\SalesOffer::STATUS_ORDERED)
        <p class="note-ok mt-4 text-sm">{{ __('sales.public.ordered') }}</p>
    @else
        @if($offer->response)
            <p class="note-ok mt-4 text-sm" data-answered="{{ $offer->response }}">{{ __('sales.public.answered.'.$offer->response, ['date' => $offer->responded_at->timezone(config('app.timezone'))->format('j. n. Y')]) }}</p>
        @endif
        <section class="card mt-4 p-4">
            <h2 class="text-lg font-bold">{{ __('sales.public.interested.title') }}</h2>
            <p class="mt-1 text-sm text-muted">{{ __('sales.public.interested.hint') }}</p>
            <form method="post" action="{{ route('sales.public.interested', $offer->token) }}" class="mt-3 space-y-3">@csrf
                <label class="lbl">{{ __('sales.public.message') }}<textarea name="message" rows="3" class="field" maxlength="2000">{{ old('message') }}</textarea></label>
                <fieldset class="grid gap-3 sm:grid-cols-2">
                    <legend class="lbl mb-1">{{ __('sales.public.invoice') }}</legend>
                    <label class="text-sm font-medium">{{ __('sales.public.invoice.name') }}<input name="invoice[name]" class="field" maxlength="200" value="{{ old('invoice.name', $offer->invoice['name'] ?? $offer->municipality) }}" autocomplete="organization"></label>
                    <label class="text-sm font-medium">{{ __('sales.public.invoice.ico') }}<input name="invoice[ico]" class="field" maxlength="20" inputmode="numeric" value="{{ old('invoice.ico', $offer->invoice['ico'] ?? '') }}"></label>
                    <label class="text-sm font-medium sm:col-span-2">{{ __('sales.public.invoice.address') }}<input name="invoice[address]" class="field" maxlength="300" value="{{ old('invoice.address', $offer->invoice['address'] ?? '') }}" autocomplete="street-address"></label>
                    <label class="text-sm font-medium sm:col-span-2">{{ __('sales.public.invoice.contact') }}<input name="invoice[contact]" class="field" maxlength="300" value="{{ old('invoice.contact', $offer->invoice['contact'] ?? collect([$offer->contact_name, $offer->email, $offer->phone])->filter()->implode(', ')) }}"></label>
                </fieldset>
                @error('invoice.ico')<p class="text-sm text-warn">{{ $message }}</p>@enderror
                <button class="btn-primary w-full sm:w-auto">{{ __('sales.public.interested.button') }}</button>
            </form>
        </section>
        <section class="card mt-3 p-4">
            <form method="post" action="{{ route('sales.public.declined', $offer->token) }}" class="space-y-2">@csrf
                <label class="lbl">{{ __('sales.public.declined.reason') }}<input name="message" class="field" maxlength="2000"></label>
                <button class="btn-secondary w-full sm:w-auto">{{ __('sales.public.declined.button') }}</button>
            </form>
        </section>
    @endif

    <section class="mt-6 text-sm">
        <p>{{ __('sales.public.contact') }} <strong>{{ $seller?->name }}</strong>@if($seller?->email), <a class="underline" href="mailto:{{ $seller->email }}">{{ $seller->email }}</a>@endif @if($seller?->phone), <a class="underline" href="tel:{{ preg_replace('/[^0-9+]/', '', $seller->phone) }}">{{ $seller->phone }}</a>@endif</p>
    </section>
    <p class="mt-4 text-xs text-muted" data-cuzk-credit>{{ $credit }} · <a class="underline" href="{{ $terms }}" target="_blank" rel="noopener">{{ __('map.attribution.cuzk.terms') }}</a></p>
</div>
@endsection
