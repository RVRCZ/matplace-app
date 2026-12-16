<x-tool-section id="decor" :title="$sections['decor']">
    <p class="hint !text-xs" id="charm-blank">{{ __('charm.empty') }}</p>
    <button id="charm-logo-upload" type="button" class="btn-quiet w-full gap-2 text-sm" hidden>
        <x-icon name="image" class="h-4 w-4" />{{ __('charm.change') }}
    </button>
    <p class="hint !text-xs">{{ __('charm.limitSide') }}</p>
    <p id="charm-contrast" hidden class="text-sm text-danger" role="alert">{{ __('charm.contrast') }}</p>
    <div id="decor-texts" class="space-y-2"></div>
    <div id="decor-panel" class="space-y-3"></div>
    <p class="text-sm text-ink" role="status" id="charm-back-info" hidden></p>
    <details class="text-sm" id="charm-names">
        <summary class="cursor-pointer py-2 font-semibold text-ink underline underline-offset-4">{{ __('charm.list') }}</summary>
        <label for="charm-list" class="hint">{{ __('charm.listHelp') }}</label>
        <textarea id="charm-list" rows="4" class="field" placeholder="Alex&#10;Daniela&#10;Martin" autocomplete="off"></textarea>
        <p id="charm-list-error" class="text-sm text-danger" role="alert" hidden>{{ __('charm.listError', ['max' => \App\Domain\Tools\ParametricGenerator::DECOR_LINE]) }}</p>
        <label class="mt-2 block" hidden id="charm-select-label">{{ __('charm.select') }}<select class="field" id="charm-select"></select></label>
    </details>
</x-tool-section>
