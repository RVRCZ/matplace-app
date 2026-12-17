{{-- Product picture of a tool (3:2). Decorative: the card names the tool right below it, so the alt text stays empty. Falls back to the small drawing when a tool has no picture yet, so a new tool never shows a hole.
     `eager`: on the first screen, loaded at once; `priority` (default = eager): the one picture the browser fetches first, so one page asks it of one picture only (docs/AN.md §12.4). --}}
@php
    $photo = ! empty($catalogue) ? (['charm' => 'front', 'pet' => 'max', 'trophy' => ! empty($pick) ? 'rook' : 'king'][$key] ?? null) : null;
    $illustrated = (! empty($homeArt) || ! empty($catalogue)) && is_file(public_path("img/home/tools/{$key}-800.jpg"));
    $base = $illustrated ? 'img/home/tools/'.$key : 'img/tools/'.$key;
@endphp
@if($photo && is_file(public_path("media/tool-prints/{$photo}.webp")))
    @include('tools._print_photo', ['gallery' => false])
@elseif(is_file(public_path($base.'-800.jpg')))
    {{-- the files keep their names when a picture is redrawn and the browser keeps them for 30 days: the version
         in the address (the file's time) makes everybody see the new picture at once (13 Oct 2026) --}}
    @php $v = '?v='.filemtime(public_path($base.'-800.jpg')); @endphp
    @php $large = $illustrated && is_file(public_path($base.'-1200.webp')); @endphp
    <picture>
        <source type="image/webp" srcset="{{ asset($base.'-480.webp').$v }} 480w, {{ asset($base.'-800.webp').$v }} 800w{{ $large ? ', '.asset($base.'-1200.webp').$v.' 1200w' : '' }}" sizes="{{ $sizes ?? '(min-width: 1024px) 340px, (min-width: 640px) 50vw, 100vw' }}">
        <img src="{{ asset($base.'-800.jpg').$v }}" alt="{{ $illustrated ? ($homeAlt ?? '') : '' }}" width="800" height="533" loading="{{ !empty($eager) ? 'eager' : 'lazy' }}" @if($priority ?? !empty($eager)) fetchpriority="high" @endif decoding="async" class="block aspect-[3/2] h-auto w-full bg-[#F3EEE6] object-cover">
    </picture>
@else
    @include('tools.art', ['key' => $key])
@endif
