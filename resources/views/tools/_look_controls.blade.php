{{--
    Two controls shared by the pet page and the bust/figure page (resources/js/calc/look_controls.ts):
      part = faces  - "Hrubost": how many facets the faceted figure has (shown only for the style "lowpoly")
      part = height - "Výška podstavce": the height of the base in mm; nothing sent = the automatic height
--}}
@if($part === 'faces')
    @php($d = \App\Domain\Generation\PedestalChanger::class)
    <fieldset id="figure-faces-box" class="hidden mt-3">
        <label class="lbl">{{ __('look.faces') }} <span id="figure-faces-val" class="num font-normal text-muted">{{ $d::FACES_DEFAULT }}</span>
            <input id="figure-faces" name="faces" type="range" min="{{ $d::FACES_MIN }}" max="{{ $d::FACES_MAX }}" step="100" value="{{ $d::FACES_DEFAULT }}" disabled class="mt-1 w-full accent-ink">
            <span class="mt-1 block text-xs font-normal text-muted">{{ __('look.faces.hint') }}</span>
        </label>
        <p class="mt-2 text-xs text-ink">{{ __('look.lowpoly.note') }}</p>
        <p id="figure-lowpoly-failed" class="mt-2 hidden text-xs text-muted" aria-live="polite">{{ __('look.lowpoly.failed') }}</p>
    </fieldset>
@else
    <div id="figure-height-box" class="mt-3" data-auto="{{ __('look.height.auto') }}">
        <label class="lbl">{{ __('look.height') }} <span id="figure-height-val" class="num font-normal text-muted"></span>
            {{-- the slider has no name: the automatic height sends nothing, a chosen one travels in the hidden field --}}
            <input id="figure-height" type="range" min="2" max="40" step="0.5" value="5" class="mt-1 w-full accent-ink">
            <span class="mt-1 block text-xs font-normal text-muted">{{ __('look.height.hint') }}</span>
        </label>
        <input id="figure-ped-h" type="hidden" name="pedestal_h" value="">
        <button id="figure-height-auto" type="button" class="hidden mt-1 text-xs font-medium text-ink underline decoration-line underline-offset-4 hover:decoration-ink">{{ __('look.height.reset') }}</button>
        <p id="figure-stable" class="mt-2 hidden text-xs text-ink" aria-live="polite">{{ __('look.stable') }}</p>
    </div>
@endif
