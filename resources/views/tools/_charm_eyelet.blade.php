{{-- The charm's eyelet as three tiles (the bust's style tiles): on top, anywhere on the outline, none. "On top" and "elsewhere" are the
     page's own choice `eye_at` (data-choice, so params, undo, presets and ?from= work as ever); "none" is the same group's third radio,
     which param.ts keeps in step with the tick `eyelet` (in the folded settings). The eyelet's fine position and hole are in the fold. --}}
@php($tileOf = fn ($on) => 'flex cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border border-slate-300 bg-white px-0.5 py-2.5 text-center text-[12px] tracking-tight leading-tight text-ink [overflow-wrap:normal] [word-break:keep-all] min-w-0 has-[:checked]:border-ink has-[:checked]:ring-1 has-[:checked]:ring-ink has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action')
<fieldset id="charm-eye-tiles">
    <legend class="sr-only">{{ $tr('c', 'eye_at') }}</legend>
    <div class="grid grid-cols-3 gap-1.5" role="radiogroup">
        @foreach($choices['eye_at'] as $i => $o)
            @include('tools._choice', ['key' => 'eye_at', 'tile' => true])
        @endforeach
        <label class="{{ $tileOf(true) }}">
            <input type="radio" name="c-eye_at" data-eye-none value="none" class="sr-only">{{ __('param.charm.eye.none') }}
        </label>
    </div>
    <p class="hint mt-2 !text-xs">{{ __('param.shape.eyelet.drag') }}</p>
</fieldset>
