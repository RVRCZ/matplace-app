{{-- The dot of a filament colour, one look for every page (docs/AL.md §27): a plain colour is its hex, a dual two halves
     with a hard diagonal edge, a triple three sectors, a rainbow a turn through its own colours (ColorPatterns::css; the
     browser's twin is dotCss() in resources/js/calc/color_dot.ts). `color` is a FarmColor or null (`empty` = the
     background of a position that holds nothing); the classes (size, corners, border) are the caller's. A patterned
     colour names itself in title and aria-label; a plain one is exactly the span the pages always drew. --}}
@props(['color' => null, 'empty' => '#fff'])
@php $patterned = $color?->isPatterned() ?? false; @endphp
<span {{ $attributes }} style="background: {{ $patterned ? $color->dotCss() : ($color?->hex ?? $empty) }}"@if($patterned) role="img" title="{{ $color->dotLabel() }}" aria-label="{{ $color->dotLabel() }}" data-pattern="{{ $color->patternKind() }}"@endif></span>
