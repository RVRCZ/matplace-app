{{-- the way to the file field: the price from a file on the home page, and the check alone for who only wants to know --}}
<div class="mt-4 flex flex-col gap-2 sm:flex-row" data-page-upload>
    <a href="{{ route('home') }}#router-file" class="btn-primary gap-2"><x-icon name="upload" class="h-5 w-5 shrink-0" />{{ __('router.file_link') }}</a>
    @if(\App\Domain\Tools\ToolVisibility::isPublic('check'))<a href="{{ route('tools.check') }}" class="btn-secondary">{{ __('page.upload.check') }}</a>@endif
</div>
