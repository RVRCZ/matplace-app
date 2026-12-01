{{-- One chip of a choice of the tool page. A value with an icon of its own (ParametricGenerator::CHOICE_ICONS) shows the icon above its name. --}}
{{-- $tile: a big tile like the bust's style tiles (tools/figure.blade.php), the charm's page --}}
@php($tileClass = 'flex cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border border-slate-300 bg-white px-0.5 py-2.5 text-center text-[12px] tracking-tight leading-tight text-ink [overflow-wrap:normal] [word-break:keep-all] min-w-0 has-[:checked]:border-ink has-[:checked]:ring-1 has-[:checked]:ring-ink has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action')
@php($icon = in_array($o, \App\Domain\Tools\ParametricGenerator::CHOICE_ICONS[$key] ?? [], true) ? ($key === 'body' ? 'shape-' : $key.'-').$o : null)
<label @class(['tool-choice' => ! ($tile ?? false), $tileClass => ($tile ?? false), 'flex w-[4.75rem] flex-col items-center gap-0.5 px-1 text-center text-[11px] leading-tight' => $icon && ! ($tile ?? false)]) @if($icon) title="{{ $tr('o', $o) }}" @endif>
    <input type="radio" name="c-{{ $key }}" data-choice="{{ $key }}" value="{{ $o }}" class="sr-only" @checked($i === 0) @if($icon) aria-label="{{ $tr('o', $o) }}" @endif>@if($icon)<x-icon :name="$icon" class="h-6 w-6" /><span>{{ $tr('o', $o) }}</span>@else{{ $tr('o', $o) }}@endif
</label>
