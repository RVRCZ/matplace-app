<!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 5mm 6mm; }
    body { font-family: DejaVu Sans, sans-serif; color: #000; margin: 0; }
    .from { font-size: 7.5pt; line-height: 1.25; }
    .to { font-size: 14pt; line-height: 1.35; margin: 11mm 0 0 14mm; }
    .number { position: fixed; bottom: 0; left: 0; font-size: 7pt; }
</style>
</head>
<body>
{{-- one label, 105 × 74 mm: the sender small in the upper left corner, the recipient big, the order's number at the bottom --}}
<div class="from">{{ $from }}</div>
<div class="to">
    <strong>{{ $to['name'] ?? '' }}</strong><br>
    {{ $to['street'] ?? '' }}<br>
    {{ trim(($to['zip'] ?? '').' '.($to['city'] ?? '')) }}
</div>
<div class="number">{{ $order->number }}</div>
</body>
</html>
