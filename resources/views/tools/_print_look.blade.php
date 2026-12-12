{{--
    Under the preview of a statuette made from a photo (the pet page, the bust/figure page; resources/js/calc/print_look.ts):
    the photo's colours or the statuette as we print it, in filament colours, and the dots of the colours the figure can be
    had in. Roman, 12 Dec 2026: the page showed the dog in the photo's colours and the order a copper statuette, and the
    visitors left there. Shown once a model with its colours is on the stage; the dots only where the page leads to the order.
--}}
@php
    $lookColours = [];
    try {
        $lookColours = \App\Support\NextStep::direct($tool) ? \App\Domain\Tools\ModelPainter::figureColours() : [];
    } catch (\Throwable $e) {
        report($e);
    }
@endphp
<div id="figure-look" class="hidden border-t border-line px-4 py-2" data-url="{{ url('/api/files/:uuid/print-colour') }}">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
        <div class="tool-bar" role="group" aria-label="{{ __('look.print.group') }}">
            <button type="button" id="figure-look-photo" class="tool-bar-btn" aria-pressed="true">{{ __('look.print.photo') }}</button>
            <button type="button" id="figure-look-print" class="tool-bar-btn" aria-pressed="false">{{ __('look.print.print') }}</button>
        </div>
        @if($lookColours)
            <div id="figure-look-colours" class="flex flex-wrap items-center gap-1.5" role="group" aria-label="{{ __('look.print.colours') }}">
                @foreach($lookColours as $c)
                    <button type="button" class="tool-swatch-sm" data-colour="{{ $c['id'] }}" data-hex="{{ $c['hex'] }}" style="background-color: {{ $c['hex'] }}" title="{{ $c['name'] }}" aria-label="{{ $c['name'] }}" aria-pressed="false"></button>
                @endforeach
            </div>
        @endif
    </div>
    <p class="mt-1.5 text-xs text-muted">{{ __($lookColours ? 'look.print.note' : 'look.print.note.plain') }}</p>
</div>
