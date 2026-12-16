{{-- Only the posters load with the page. A customer starts each silent clip explicitly. --}}
<dialog id="print-samples" aria-labelledby="print-samples-title"
        class="m-auto max-h-[92dvh] w-[94vw] overflow-y-auto overscroll-contain rounded-2xl bg-white text-ink shadow-xl backdrop:bg-black/60">
    <div class="sticky top-0 z-10 flex items-center justify-between gap-2 border-b border-line bg-white py-2 pl-4 pr-2">
        <h2 id="print-samples-title" class="text-lg font-semibold leading-tight">{{ __('prints.'.$tool.'.title') }}</h2>
        <form method="dialog"><button class="tool-icon-btn" aria-label="{{ __('imgwin.close') }}" autofocus><x-icon name="x" class="h-5 w-5" /></button></form>
    </div>
    <div class="p-4">
        <div class="print-grid">
            @foreach($printSamples as $item)
                <figure class="min-w-0">
                    @php $label = __('prints.'.$item.'.name'); @endphp
                    @if($tool === 'charm')
                        <div class="print-frame print-{{ $item }} rounded-xl">
                            <img src="{{ asset('media/tool-prints/'.$item.'.webp') }}" alt="{{ __('prints.'.$item.'.alt') }}" decoding="async">
                        </div>
                    @else
                        <button type="button" class="print-frame print-{{ $item }} rounded-xl" data-play-print aria-label="{{ __('tools.video.play') }} · {{ $label }}">
                            <img src="{{ asset('media/tool-prints/'.$item.'.webp') }}" alt="{{ __('prints.'.$item.'.alt') }}" decoding="async">
                            <span class="absolute right-2 top-2 grid h-8 w-8 place-items-center rounded-full bg-slate-950/75 text-sm text-white sm:h-11 sm:w-11" aria-hidden="true">▶</span>
                        </button>
                        <video class="print-frame print-{{ $item }} rounded-xl bg-black" hidden controls muted playsinline preload="none"
                               aria-label="{{ __('prints.'.$item.'.alt') }}" data-src="{{ asset('media/tool-prints/'.$item.'.mp4') }}"></video>
                    @endif
                    <figcaption class="mt-2 text-sm">
                        <strong class="block text-base font-semibold">{{ $label }}</strong>
                        <span class="text-muted">{{ __('prints.'.$item.'.caption') }}</span>
                    </figcaption>
                    @if($tool === 'trophy')
                        <button type="button" data-print-variant="{{ $item === 'rook' ? 'chess_4' : 'chess_2' }}" hidden class="btn-ink mt-2 w-full !px-2 text-sm">{{ __('prints.'.$item.'.pick') }}</button>
                    @endif
                </figure>
            @endforeach
        </div>
        @if($tool === 'charm')
            <p class="mt-3 text-xs text-muted">{{ __('prints.charm.note') }}</p>
        @endif
    </div>
</dialog>
