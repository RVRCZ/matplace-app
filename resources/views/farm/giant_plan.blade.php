<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<title>{{ __('giant_farm.plan.title') }} {{ $order->number }}</title>
<style>
    @page { margin: 16mm 15mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #111827; }
    h1 { font-size: 20px; margin: 0 0 4px; }
    h2 { font-size: 14px; margin: 0 0 6px; }
    .muted { color: #6b7280; }
    .page { page-break-before: always; }
    .plan { position: relative; border: 1px solid #94a3b8; margin: 6px 0 8px; }
    .cell { position: absolute; border: 0.6px solid #475569; background: #f1f5f9; text-align: center; font-weight: bold; overflow: hidden; }
    .dot { position: absolute; width: 5px; height: 5px; margin: -2.5px 0 0 -2.5px; background: #0f766e; border-radius: 3px; }
    ol li, ul li { margin-bottom: 3px; }
    table { border-collapse: collapse; width: 100%; }
    td, th { border-bottom: 1px solid #e5e7eb; padding: 3px 5px; text-align: left; vertical-align: top; }
</style>
</head>
<body>
@php
    // the drawings: millimetres of the statue → points of the paper
    $fit = fn (float $w, float $h, float $maxW, float $maxH): float => min($maxW / max(1, $w), $maxH / max(1, $h));
    $pairs = fn (array $list): string => implode('; ', array_map(fn ($j) => '#'.$j['a'].' + #'.$j['b'].' ('.($j['key'] ? __('giant_farm.plan.key') : ($j['pins'] ? __('giant_farm.plan.pins', ['n' => $j['pins']]) : __('giant_farm.plan.no_pins'))).')', $list));
@endphp
<h1>{{ __('giant_farm.plan.title') }}</h1>
<div class="muted">{{ $order->number }} · {{ $order->modelFile?->original_name }} · matplace.com</div>
<p>{{ __('giant_farm.plan.intro') }}</p>

@if($front)
    @php($k = $fit($front['w'], $front['h'], 330, 420))
    <h2>{{ __('giant_farm.plan.front') }}</h2>
    <div class="plan" style="width: {{ $front['w'] * $k }}px; height: {{ $front['h'] * $k }}px;">
        @foreach($front['cells'] as $c)
            @php($size = max(5, min(12, $c['h'] * $k * 0.4, $c['w'] * $k / max(3, strlen(implode(', ', $c['n']))) * 1.6)))
            <div class="cell" style="left: {{ $c['x'] * $k }}px; top: {{ $c['y'] * $k }}px; width: {{ $c['w'] * $k }}px; height: {{ $c['h'] * $k }}px; font-size: {{ $size }}px; line-height: {{ $c['h'] * $k }}px;">{{ implode(', ', $c['n']) }}</div>
        @endforeach
    </div>
    <div class="muted">{{ __('giant_farm.plan.front_note') }}</div>
@endif

<div class="page"></div>
<h2>{{ __('giant_farm.plan.need_title') }}</h2>
<ul>
    <li>{{ __('giant_farm.plan.need_glue') }}</li>
    <li>{{ __('giant_farm.plan.need_filler') }}</li>
    <li>{{ __('giant_farm.plan.need_tape') }}</li>
    @if($drains)<li>{{ __('giant_farm.plan.need_sand') }}</li>@endif
</ul>
<h2>{{ __('giant_farm.plan.steps_title') }}</h2>
<ol>
    <li>{{ __('giant_farm.plan.step_sort') }}</li>
    <li>{{ $joint === 'dovetail' && $keys ? __('giant_farm.plan.step_dry_keys', ['n' => $keys]) : ($pins ? __('giant_farm.plan.step_dry_pins', ['n' => $pins]) : __('giant_farm.plan.step_dry')) }}</li>
    <li>{{ __('giant_farm.plan.step_layer') }}</li>
    <li>{{ __('giant_farm.plan.step_stack') }}</li>
    @if($drains)<li>{{ __('giant_farm.plan.step_sand') }}</li>@endif
    <li>{{ __('giant_farm.plan.step_anchor') }}</li>
    <li>{{ __('giant_farm.plan.step_finish') }}</li>
</ol>
<h2>{{ __('giant_farm.plan.boxes_title') }}</h2>
<table>
    <tr><th>{{ __('giant_farm.plan.box') }}</th><th>{{ __('giant_farm.plan.weight') }}</th><th>{{ __('giant_farm.plan.parts') }}</th></tr>
    @foreach($boxes as $i => $b)
        <tr><td>{{ $i + 1 }} / {{ count($boxes) }}</td><td>{{ number_format($b['grams'] / 1000, 1, ',', ' ') }} kg</td><td>{{ implode(', ', $b['parts']) }}</td></tr>
    @endforeach
</table>

@foreach($layers as $l)
    @php($k = $fit($l['w'], $l['d'], 480, 380))
    <div class="page"></div>
    <h2>{{ __('giant_farm.plan.layer', ['n' => $l['n'], 'of' => count($layers)]) }}</h2>
    <div class="muted">{{ __('giant_farm.plan.layer_height', ['from' => round($l['from'] / 10), 'to' => round($l['to'] / 10)]) }} · {{ __('giant_farm.plan.parts') }}: {{ implode(', ', array_map(fn ($p) => '#'.$p['n'], $l['parts'])) }}</div>
    <div class="plan" style="width: {{ $l['w'] * $k }}px; height: {{ $l['d'] * $k }}px;">
        @foreach($l['parts'] as $p)
            <div class="cell" style="left: {{ $p['x'] * $k }}px; top: {{ $p['y'] * $k }}px; width: {{ $p['w'] * $k }}px; height: {{ $p['h'] * $k }}px; font-size: {{ max(7, min(18, $p['h'] * $k * 0.4)) }}px; line-height: {{ $p['h'] * $k }}px;">{{ $p['n'] }}</div>
        @endforeach
        @foreach($l['dots'] as $d)
            <div class="dot" style="left: {{ $d['x'] * $k }}px; top: {{ $d['y'] * $k }}px;"></div>
        @endforeach
    </div>
    <div class="muted">{{ __('giant_farm.plan.layer_note') }}@if($l['dots']) {{ __('giant_farm.plan.dots_note') }}@endif</div>
    @if($l['side'])<p><strong>{{ __('giant_farm.plan.side') }}</strong> {{ $pairs($l['side']) }}</p>@endif
    @if($l['down'])<p><strong>{{ __('giant_farm.plan.down') }}</strong> {{ $pairs($l['down']) }}</p>@endif
@endforeach
</body>
</html>
