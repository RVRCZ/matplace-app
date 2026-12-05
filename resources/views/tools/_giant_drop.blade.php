{{-- The window of the giant statue in the empty viewer (docs/AW.md §D.1): three equal ways in, side by side and all visible at once (Roman, 1 Dec 2026:
     his own 3D model is as good as a photo, not hidden under a link): a photo of a whole person, a model file, an earlier design of this visitor.
     resources/js/calc/giant.ts drives it; after the first model the window goes and the model stands on the stage. --}}
<div id="giant-drop" class="flex w-full max-w-3xl flex-col gap-2 lg:max-h-full lg:overflow-y-auto rounded-xl border-2 border-dashed border-slate-400 bg-card/95 px-4 py-3 text-left shadow-sm">
    <div class="text-center">
        <span class="text-lg font-semibold text-ink">{{ __('giant.window.title') }}</span>
        <p class="text-xs text-muted">{{ __('giant.window.hint') }}</p>
    </div>

    <div class="grid gap-3 md:grid-cols-3">
        {{-- 1: a photo of a whole person (the bust's generator, a figure) --}}
        <section data-way="photo" class="flex flex-col gap-2 rounded-lg border border-line bg-white p-3">
            <h2 class="flex items-center gap-1.5 text-sm font-semibold text-ink"><x-icon name="person-standing" class="h-4 w-4" />{{ __('giant.way.photo') }}</h2>
            <p class="text-xs text-muted">{{ __('giant.way.photo.hint') }}</p>
            @if($generator)
                <span class="relative flex h-24 items-center justify-center overflow-hidden rounded-lg border border-dashed border-slate-400 bg-slate-50 text-muted" data-photo-box>
                    <x-icon name="camera" class="h-6 w-6" />
                    <img data-photo-preview src="" alt="" class="absolute inset-0 hidden h-full w-full object-cover">
                </span>
                <div class="flex gap-2">
                    <button type="button" id="giant-photo-pick" class="btn-secondary !min-h-9 flex-1 gap-1 px-2 !py-1 text-xs"><x-icon name="upload" class="h-4 w-4" />{{ __('photo.upload') }}</button>
                    <label data-touch-only class="btn-secondary hidden !min-h-9 flex-1 cursor-pointer gap-1 px-2 !py-1 text-xs has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-action"><x-icon name="camera" class="h-4 w-4" />{{ __('photo.shoot') }}
                        <input type="file" accept="image/*" capture="environment" id="giant-photo-shot" class="sr-only"></label>
                </div>
                <input type="file" accept="image/*" id="giant-photo" class="sr-only" tabindex="-1">
                <p data-desktop-only class="text-xs text-muted">{{ __('photo.drag') }}</p>
                @include('tools._consent_row', ['class' => 'text-xs'])
                <label data-consent-label class="flex items-start gap-2 text-xs text-ink {{ auth()->user()?->photo_consent_at ? 'hidden' : '' }}"><input id="giant-consent" type="checkbox" required @checked((bool) auth()->user()?->photo_consent_at) class="mt-0.5 h-5 w-5 shrink-0 accent-ink"><span>{{ __('figure.consent') }}</span></label>
                <button type="button" id="giant-photo-go" class="btn-primary w-full gap-1.5 text-sm" disabled><x-icon name="sparkles" class="h-4 w-4" /><span data-create-text>{{ __('giant.photo.go') }}</span></button>
            @else
                <p class="text-xs text-muted">{{ __('figure.unavailable') }}</p>
            @endif
        </section>

        {{-- 2: a model file (STL, 3MF, OBJ; from Printables too) --}}
        <section data-way="file" class="flex flex-col gap-2 rounded-lg border border-line bg-white p-3">
            <h2 class="flex items-center gap-1.5 text-sm font-semibold text-ink"><x-icon name="box" class="h-4 w-4" />{{ __('giant.way.file') }}</h2>
            <p class="text-xs text-muted">{{ __('giant.way.file.hint') }}</p>
            <span class="flex h-24 items-center justify-center rounded-lg border border-dashed border-slate-400 bg-slate-50 text-muted"><x-icon name="upload" class="h-6 w-6" /></span>
            <button type="button" id="giant-file-pick" class="btn-secondary w-full gap-1 text-sm"><x-icon name="upload" class="h-4 w-4" />{{ __('giant.file.pick') }}</button>
            <input type="file" accept=".stl,.3mf,.obj,model/stl,model/obj" id="giant-file" class="sr-only" tabindex="-1">
            <p data-desktop-only class="text-xs text-muted">{{ __('giant.file.drag') }}</p>
        </section>

        {{-- 3: an earlier design of this visitor, with its picture --}}
        <section data-way="mine" class="flex flex-col gap-2 rounded-lg border border-line bg-white p-3">
            <h2 class="flex items-center gap-1.5 text-sm font-semibold text-ink"><x-icon name="rotate-ccw" class="h-4 w-4" />{{ __('giant.way.mine') }}</h2>
            <p class="text-xs text-muted">{{ __('giant.way.mine.hint') }}</p>
            <div id="giant-mine" class="grid max-h-48 grid-cols-3 gap-1.5 overflow-y-auto"></div>
            <p id="giant-mine-none" class="text-xs text-muted">{{ __('giant.mine.none') }}</p>
        </section>
    </div>

    <p class="text-center text-xs text-muted">{{ __('giant.window.tip') }}</p>
    <p id="giant-msg" class="hidden text-center text-xs font-medium text-danger" role="alert"></p>
    <p id="giant-blocker" class="hidden text-center text-xs text-muted" aria-live="polite"></p>
</div>
