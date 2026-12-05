<x-mail::message>
{{ __('giant.inquiry.mail.hello') }}

@if($kind === 'received')
{{ __('giant.inquiry.mail.received.body', ['cm' => $cm]) }}
@else
{{ __('giant.inquiry.mail.offer.body', ['cm' => $cm]) }}

@if($total)
**{{ __('giant.inquiry.mail.offer.price', ['total' => $total]) }}**

{{ __('giant.inquiry.mail.offer.terms', ['percent' => $percent, 'deposit' => $deposit, 'rest_percent' => $restPercent, 'rest' => $rest]) }}
@endif

{{ __('giant.inquiry.mail.offer.not_taken') }}

@if($parts && $days)
{{ trans_choice('giant.inquiry.mail.offer.facts', $days, ['parts' => $parts, 'days' => $days]) }} {{ __($parcel ? 'giant.ship.parcel' : 'giant.ship.pallet') }}
@endif

@if($link)
<x-mail::button :url="$link">
{{ __('giant.inquiry.mail.offer.button') }}
</x-mail::button>
@endif

{{ __('giant.inquiry.mail.offer.reply') }}
@endif
</x-mail::message>
