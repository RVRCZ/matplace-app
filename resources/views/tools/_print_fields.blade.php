{{-- The last step of every tool's page: the material and how many pieces (the calculator opens with them: Stage.material, Stage.quantity). Shared by the numbered step and the folded "More settings" of tools/page.blade.php. --}}
{{-- the material over the whole width of the panel: beside the number of pieces its name was cut off ("Běžný plast (PL") --}}
<div class="grid gap-3">
    <label class="lbl">{{ __('calc.material') }}
        <select id="param-material" class="field">
            @foreach($materials as $m)<option value="{{ $m['code'] }}" @selected($m['code'] === ($config['default_material'] ?? null))>{{ $m['label'] }} ({{ $m['code'] }})</option>@endforeach
        </select>
    </label>
    {{-- a giant statue is one statue: no number of pieces (docs/AW.md) --}}
    @if(empty($noQty) && !(($tool ?? '') === 'charm' && ($module ?? '') === 'param'))
    <label class="lbl">{{ __('calc.quantity') }}
        <input id="param-qty" type="number" inputmode="numeric" min="1" max="1000" value="1" class="field block !w-24">
    </label>
    @endif
</div>
