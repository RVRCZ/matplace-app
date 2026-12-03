{{-- The kind of a colour and the real colours of a patterned spool (docs/AL.md §27), inside a colour's form (the filament's
     detail and a colour's row in "Materiály a barvy"; FarmCatalogController::saveColor). As many colour fields as the kind
     takes (dual 2, triple 3, rainbow 3–8): the script adds the missing ones and switches off the ones over the count, so
     they are not sent. The preview is the dot the customer sees (the same CSS as ColorPatterns::css).
     `$color` = the FarmColor of the form; `$showError` = say a refused count here (a page of one form). --}}
@php
    $patternNow = $color->patternKind();
    $stops = $color->stops();
    $live = count($stops);
@endphp
<fieldset class="rounded-xl bg-slate-50 p-3" data-pattern-box>
    <legend class="px-1 text-xs font-semibold text-slate-600">{{ __('farm.pattern_admin.title') }}</legend>
    <div class="flex flex-wrap items-end gap-3">
        <label class="block text-xs font-semibold text-slate-600"><span class="sr-only">{{ __('farm.pattern_admin.title') }}</span>
            <select name="pattern" data-pattern-kind class="mt-1 block rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal">
                @foreach(\App\Domain\Farm\ColorPatterns::KINDS as $k)
                    <option value="{{ $k }}" @selected($k === $patternNow)>{{ __('farm.pattern_admin.kind.'.$k) }}</option>
                @endforeach
            </select>
        </label>
        <label class="block text-xs font-semibold text-slate-600 {{ $patternNow === 'rainbow' ? '' : 'hidden' }}" data-pattern-count-box>{{ __('farm.pattern_admin.count') }}
            <select data-pattern-count class="mt-1 rounded-lg border border-slate-300 px-3 py-2 text-sm font-normal">
                @for($n = 3; $n <= 8; $n++)<option value="{{ $n }}" @selected($n === max(3, $live))>{{ $n }}</option>@endfor
            </select>
        </label>
        <div class="{{ $live ? '' : 'hidden' }}" data-pattern-stops-box>
            <span class="block text-xs font-semibold text-slate-600">{{ __('farm.pattern_admin.colors') }}</span>
            <span class="mt-1 flex flex-wrap gap-1" data-pattern-stops data-label="{{ __('farm.pattern_admin.colors') }}">
                @foreach($stops as $i => $stop)
                    <input type="color" name="hexes[]" value="{{ $stop }}" aria-label="{{ __('farm.pattern_admin.colors') }} {{ $i + 1 }}" data-pattern-stop class="h-9 w-10 rounded-lg border border-slate-300">
                @endforeach
            </span>
        </div>
        <div>
            <span class="block text-xs font-semibold text-slate-600">{{ __('farm.pattern_admin.preview') }}</span>
            <span class="mt-1 block h-9 w-9 rounded-full border border-slate-300" data-pattern-preview style="background: {{ $color->dotCss() }}"></span>
        </div>
    </div>
    <p class="mt-2 text-xs font-normal text-slate-500">{{ __('farm.pattern_admin.hint') }}</p>
    @if($showError ?? false)
        @error('hexes')
            <p class="mt-1 text-xs text-red-700">{{ $message }}</p>
        @enderror
    @endif
</fieldset>
@once
<script>
    // the kind decides how many colour fields are live; the preview is drawn the way ColorPatterns::css draws the dot
    (function () {
        var need = { solid: 0, dual: 2, triple: 3 };
        function draw(box) {
            var kind = box.querySelector('[data-pattern-kind]').value;
            var count = box.querySelector('[data-pattern-count]');
            var n = kind === 'rainbow' ? Number(count.value) : need[kind] || 0;
            var list = [];
            var row = box.querySelector('[data-pattern-stops]');
            var form = box.closest('form');
            var plain = form && form.querySelector('input[name="hex"]') ? form.querySelector('input[name="hex"]').value : '#ffffff';
            // a field for every colour the kind takes: a new one opens on the colour before it (the first on the Hex field)
            for (var have = row.querySelectorAll('[data-pattern-stop]').length; have < n; have++) {
                var el = document.createElement('input');
                var all = row.querySelectorAll('[data-pattern-stop]');
                el.type = 'color'; el.name = 'hexes[]'; el.value = all.length ? all[all.length - 1].value : plain;
                el.setAttribute('data-pattern-stop', ''); el.setAttribute('aria-label', row.dataset.label + ' ' + (have + 1));
                el.className = 'h-9 w-10 rounded-lg border border-slate-300';
                row.appendChild(el);
            }
            row.querySelectorAll('[data-pattern-stop]').forEach(function (el, i) {
                el.disabled = i >= n;
                el.classList.toggle('hidden', i >= n);
                if (i < n) list.push(el.value.toLowerCase());
            });
            box.querySelector('[data-pattern-count-box]').classList.toggle('hidden', kind !== 'rainbow');
            box.querySelector('[data-pattern-stops-box]').classList.toggle('hidden', n === 0);
            var css = kind === 'dual' ? 'linear-gradient(135deg, ' + list[0] + ' 0 50%, ' + list[1] + ' 50% 100%)'
                : kind === 'triple' ? 'conic-gradient(' + list[0] + ' 0 120deg, ' + list[1] + ' 120deg 240deg, ' + list[2] + ' 240deg 360deg)'
                : kind === 'rainbow' ? 'conic-gradient(' + list.concat([list[0]]).join(', ') + ')' : plain;
            box.querySelector('[data-pattern-preview]').style.background = css;
        }
        document.addEventListener('input', function (e) {
            var form = e.target.closest ? e.target.closest('form') : null;
            var box = form ? form.querySelector('[data-pattern-box]') : null;
            if (box && (e.target.closest('[data-pattern-box]') || e.target.name === 'hex')) draw(box);
        });
    })();
</script>
@endonce
