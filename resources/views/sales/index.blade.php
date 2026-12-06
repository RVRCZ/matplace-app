{{-- A salesperson's offers (docs/W.md section 17): the state in one tap, the note and the next step's day, resend and the public link. --}}
@extends('layouts.app', ['title' => __('sales.list.title').' · matplace', 'noindex' => true])

@php
    $money = fn ($v) => \App\Support\Money::czk((float) $v)->format();
    $tone = ['draft' => 'bg-slate-100 text-slate-700', 'sent' => 'bg-blue-50 text-blue-800', 'interested' => 'bg-green-100 text-green-900', 'considering' => 'bg-amber-50 text-amber-900',
        'declined' => 'bg-red-50 text-red-800', 'ordered' => 'bg-green-700 text-white'];
@endphp

@section('content')
<div class="mx-auto max-w-3xl" id="sales-list">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-2xl font-extrabold">{{ __('sales.list.title') }}</h1>
        <a href="{{ route('sales.offers.create') }}" class="btn-primary">{{ __('sales.list.new') }}</a>
    </div>
    @include('partials.flash')
    <nav class="mt-3 flex flex-wrap gap-2 text-sm" aria-label="{{ __('sales.list.filter') }}">
        <a href="{{ route('sales.offers.index') }}" class="chip {{ $status ? '' : 'chip-on' }}">{{ __('sales.list.all') }} ({{ array_sum($counts) }})</a>
        @foreach(\App\Models\SalesOffer::STATUSES as $s)
            @if(($counts[$s] ?? 0) > 0)<a href="{{ route('sales.offers.index', ['stav' => $s]) }}" class="chip {{ $status === $s ? 'chip-on' : '' }}">{{ __('sales.status.'.$s) }} ({{ $counts[$s] }})</a>@endif
        @endforeach
    </nav>

    <ul class="mt-4 space-y-3">
        @forelse($offers as $o)
            <li class="card p-4" data-offer="{{ $o->id }}" data-status="{{ $o->status }}">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <a href="{{ route('sales.offers.show', $o) }}" class="text-lg font-bold underline-offset-2 hover:underline">{{ $o->municipality }}</a>
                        <p class="text-sm text-muted">{{ collect([$o->contact_name, $o->contact_role])->filter()->implode(', ') }}@if($o->email) · {{ $o->email }}@endif @if($o->phone) · <a class="underline" href="tel:{{ preg_replace('/[^0-9+]/', '', $o->phone) }}">{{ $o->phone }}</a>@endif</p>
                        <p class="text-sm">{{ trans_choice('sales.list.tiles', $o->tiles, ['n' => $o->tiles, 'mm' => $o->plate_mm]) }} · {{ $money($o->price_net) }} {{ __('sales.list.net') }}
                            @if($o->sent_at)· {{ __('sales.list.sent_on', ['date' => $o->sent_at->timezone(config('app.timezone'))->format('j. n.'), 'n' => $o->sent_count]) }}@endif
                            @if($o->valid_until)· <span class="{{ $o->expired() ? 'text-warn' : '' }}">{{ __('sales.list.valid', ['date' => $o->valid_until->format('j. n. Y')]) }}</span>@endif</p>
                        @if($o->responded_at)
                            <p class="mt-1 text-sm {{ $o->response === 'interested' ? 'text-ok' : 'text-muted' }}">{{ __('sales.list.answer.'.$o->response, ['date' => $o->responded_at->timezone(config('app.timezone'))->format('j. n. H:i')]) }}@if($o->response_message): „{{ \Illuminate\Support\Str::limit($o->response_message, 160) }}“@endif</p>
                        @endif
                    </div>
                    <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $tone[$o->status] ?? '' }}">{{ __('sales.status.'.$o->status) }}</span>
                </div>

                @if($o->sent_at)
                    {{-- the state in one tap --}}
                    <form method="post" action="{{ route('sales.offers.state', $o) }}" class="mt-3 flex flex-wrap gap-1.5" aria-label="{{ __('sales.list.state') }}">@csrf
                        @foreach(\App\Models\SalesOffer::SETTABLE as $s)
                            <button name="status" value="{{ $s }}" class="chip min-h-10 {{ $o->status === $s ? 'chip-on' : '' }}" @if($o->status === $s) aria-pressed="true" @endif>{{ __('sales.status.'.$s) }}</button>
                        @endforeach
                    </form>
                @endif
                <form method="post" action="{{ route('sales.offers.state', $o) }}" class="mt-3 grid gap-2 sm:grid-cols-[1fr_auto_auto] sm:items-end">@csrf
                    <label class="text-xs font-semibold text-muted">{{ __('sales.field.note') }}<textarea name="note" rows="1" class="field !mt-0.5 text-sm" maxlength="4000">{{ $o->note }}</textarea></label>
                    <label class="text-xs font-semibold text-muted">{{ __('sales.field.next_step_on') }}<input type="date" name="next_step_on" class="field !mt-0.5 text-sm" value="{{ $o->next_step_on?->toDateString() }}"></label>
                    <button class="btn-quiet !min-h-11 text-sm">{{ __('sales.list.save_note') }}</button>
                </form>
                <div class="mt-3 flex flex-wrap gap-2 text-sm">
                    @if($o->sent_at)
                        <form method="post" action="{{ route('sales.offers.resend', $o) }}">@csrf<button class="btn-quiet !min-h-10 !px-3 !py-1.5 text-sm">{{ __('sales.list.resend') }}</button></form>
                        <button type="button" class="btn-quiet !min-h-10 !px-3 !py-1.5 text-sm" data-copy="{{ $o->publicUrl() }}" data-copied="{{ __('sales.js.copied') }}">{{ __('sales.list.copy') }}</button>
                        <a class="btn-quiet !min-h-10 !px-3 !py-1.5 text-sm" href="{{ $o->publicUrl() }}" target="_blank" rel="noopener">{{ __('sales.list.open') }}</a>
                    @else
                        <a class="btn-secondary !min-h-10 !px-3 !py-1.5 text-sm" href="{{ route('sales.offers.show', $o) }}">{{ __('sales.list.finish') }}</a>
                    @endif
                </div>
            </li>
        @empty
            <li class="card p-6 text-center text-muted">{{ __('sales.list.empty') }}</li>
        @endforelse
    </ul>
    <div class="mt-4">{{ $offers->links() }}</div>
</div>
@endsection
