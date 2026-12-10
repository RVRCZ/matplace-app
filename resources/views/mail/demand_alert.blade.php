<x-mail::message>
# Poptávka{{ $d->group_name ? ' ve skupině '.$d->group_name : '' }}

@if($d->author)**{{ $d->author }}**{{ $d->received_at ? ' · '.$d->received_at->timezone(config('app.timezone'))->format('j. n. H:i') : '' }}<br>@endif
{{ \Illuminate\Support\Str::limit($d->words(), 600) }}

@if($d->status === 'failed')
**Nabídku se nepodařilo připravit:** {{ $d->error }}
@else
**Nabízíme:** {{ $d->tool_key ? __('tools.'.$d->tool_key.'.title', [], 'cs') : 'bez hotového nástroje, potřebujeme upřesnění' }}@if($d->priceLine() !== '') · **{{ $d->priceLine() }}**@endif

@if($d->note)
Ke kontrole: {{ $d->note }}
@endif

**Návrh odpovědi (nic se neodeslalo):**

{{ $d->reply }}
@endif

@if($d->source_url)
[Otevřít příspěvek]({{ $d->source_url }})
@endif

<x-mail::button :url="$url">
Otevřít nabídku a ohodnotit
</x-mail::button>

Poptávky nanečisto, matplace.com
</x-mail::message>
