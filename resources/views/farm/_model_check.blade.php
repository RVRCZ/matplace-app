{{-- A customer's own file (from a CAD program or an AI chat): what we can check of it before the print, said right at the
     order (ModelCheck, the same report as /tools/check). Our own designs and generated figures are checked where they are made.
     Open by itself when something would spoil the print; a model without remarks keeps the one line. --}}
@php
    $mc = $order->modelFile && $order->modelFile->origin === 'upload' ? \App\Domain\Tools\ModelCheck::report($order->modelFile) : null;
    $mcTone = ['error' => 'text-red-800', 'advice' => 'text-amber-800', 'ok' => 'text-ok'];
    // the thinnest carrying place is measured on the queue after the file is ready (MeasureCarry): a page opened sooner asks once more
    $mcWaits = $mc && \App\Jobs\MeasureCarry::wanted($order->modelFile) && $order->modelFile->updated_at?->gt(now()->subMinutes(3));
@endphp
@if($mc && $mc['items'])
    <details id="farm-model-check" data-status="{{ $mc['status'] }}" @if($mcWaits) data-pending @endif class="border-t border-slate-100 px-4 py-3 text-sm" @if($mc['status'] === 'error') open @endif>
        <summary class="cursor-pointer font-semibold {{ $mcTone[$mc['status']] ?? 'text-slate-700' }}">{{ __('check.head.'.$mc['status']) }}</summary>
        @foreach(['error', 'advice', 'ok'] as $level)
            @php $rows = array_values(array_filter($mc['items'], fn ($i) => $i['level'] === $level)); @endphp
            @if($rows)
                <h3 class="mt-3 text-xs font-bold uppercase tracking-wide {{ $mcTone[$level] }}">{{ __('check.group.'.$level) }}</h3>
                <ul class="mt-1 space-y-2">
                    @foreach($rows as $row)
                        <li>
                            <span class="font-semibold text-slate-800">{{ __('check.'.$row['code'], $row['params']) }}</span>
                            @if(($impact = __('check.'.$row['code'].'.impact', $row['params'])) !== '' && $impact !== 'check.'.$row['code'].'.impact')
                                <span class="block text-slate-600">{{ $impact }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        @endforeach
        <p class="mt-3 text-xs text-slate-600">{{ __('check.disclaimer') }}</p>
    </details>
    @if($mcWaits)
        {{-- the block as the server draws it a moment later, put in place of this one (twice at most, then it stays as it is) --}}
        <script>
            (function () {
                var tries = 0;
                function again() {
                    fetch(location.href, { credentials: 'same-origin', headers: { Accept: 'text/html' } }).then(function (r) { return r.ok ? r.text() : ''; }).then(function (html) {
                        var now = document.getElementById('farm-model-check');
                        var next = html ? new DOMParser().parseFromString(html, 'text/html').getElementById('farm-model-check') : null;
                        if (now && next && !next.hasAttribute('data-pending')) {
                            if (now.open || next.getAttribute('data-status') !== now.getAttribute('data-status')) { next.open = true; }
                            now.replaceWith(next);
                        } else if (++tries < 2) {
                            setTimeout(again, 20000);
                        }
                    }).catch(function () {});
                }
                setTimeout(again, 12000);
            })();
        </script>
    @endif
@endif
