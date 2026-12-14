<ul class="mt-4 flex flex-wrap justify-center gap-x-5 gap-y-2 text-sm text-muted" aria-label="{{ __('router.trust.preview') }}">
    @foreach(array_filter(['preview' => $closed ? null : __('router.trust.preview'), 'no_signup' => __('router.trust.no_signup'), 'christmas' => $christmas ? __('router.trust.christmas', ['date' => $christmas]) : null, 'privacy' => __('router.privacy')]) as $k => $line)
        <li class="flex items-center gap-1.5" data-trust="{{ $k }}"><svg class="h-3.5 w-3.5 shrink-0 text-ok" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 10.5l4 4 8-9"/></svg>{{ $line }}</li>
    @endforeach
</ul>
