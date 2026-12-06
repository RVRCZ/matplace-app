<x-mail::message>
{{ $offer->contact_name ? __('sales.mail.hello_named', ['name' => $offer->contact_name]) : __('sales.mail.hello') }}

@if($offer->message)
{{ $offer->message }}

@endif
{{ __('sales.mail.intro', ['place' => $offer->municipality]) }}

@if($picture)
<img src="{{ $picture }}" alt="{{ __('sales.mail.picture_alt', ['place' => $offer->place_name]) }}" width="520" style="display:block;width:100%;max-width:520px;height:auto;border-radius:8px;">

@endif
**{{ __('sales.facts.what') }}** {{ $area }} {{ __('sales.facts.shows') }}

**{{ __('sales.facts.size') }}** {{ $size }}@if($scale), {{ __('sales.facts.scale', ['s' => $scale]) }}@endif


<x-mail::table>
| {{ __('sales.price.item') }} | {{ __('sales.price.amount') }} |
|:--|--:|
@foreach($priceRows as [$label, $amount])
| {{ $label }} | {{ $amount }} |
@endforeach
| **{{ __('sales.price.net') }}** | **{{ $net }}** |
| {{ __('sales.price.vat', ['pct' => $vatPercent]) }} | {{ $vat }} |
| **{{ __('sales.price.gross') }}** | **{{ $gross }}** |
</x-mail::table>

@if($vatNote)
{{ $vatNote }}

@endif
@if($validUntil)
{{ __('sales.mail.valid', ['date' => $validUntil]) }}
@endif
@if($delivery)
{{ __('sales.mail.delivery', ['text' => $delivery]) }}
@endif

<x-mail::button :url="$url">
{{ __('sales.mail.button') }}
</x-mail::button>

{{ __('sales.mail.answer') }}

{{ __('sales.mail.regards') }}<br>
**{{ $seller?->name }}**<br>
{{ $seller?->email }}@if($seller?->phone)<br>{{ $seller->phone }}@endif<br>
matplace.com

<small>{{ $credit }} · [{{ __('map.attribution.cuzk.terms') }}]({{ $terms }})</small>
</x-mail::message>
