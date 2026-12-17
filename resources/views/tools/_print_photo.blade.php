{{-- Shared public gallery stills, framed separately for the home page and the small tool cards. --}}
<span class="workshop-photo workshop-{{ $photo }} {{ $gallery ? 'workshop-gallery' : '' }}">
    <img src="{{ asset('media/tool-prints/'.$photo.'.webp') }}" alt="{{ $gallery ? __('prints.'.$photo.'.alt') : '' }}"
         loading="{{ ! empty($eager) ? 'eager' : 'lazy' }}" decoding="async">
</span>
