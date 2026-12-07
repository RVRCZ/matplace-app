<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Farm\ColorCatalog;
use App\Domain\Farm\ColorPatterns;
use App\Domain\Farm\ColorPhotoProposals;
use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\FarmState;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\ProfileLibrary;
use App\Domain\Farm\Shop\ShopFetcher;
use App\Domain\Farm\SlotRules;
use App\Domain\Farm\TrophyFilament;
use App\Domain\Farm\Wallet;
use App\Http\Controllers\Controller;
use App\Models\CreditTransaction;
use App\Models\Farm;
use App\Models\FarmAgent;
use App\Models\FarmColor;
use App\Models\FarmColorPhotoProposal;
use App\Models\FarmMaterial;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterMaterial;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Farm data an admin maintains: printers and their slots, materials, colours, prices and limits, agents, credit corrections. */
class FarmCatalogController extends Controller
{
    // ── printers ─────────────────────────────────────────────────────────────
    public function printers(): View
    {
        return view('admin.farm.printers', [
            'printers' => FarmPrinter::with(['slots.color.material', 'agent'])->orderBy('id')->get(),
            'calibration' => $this->calibration(),
        ]);
    }

    public function editPrinter(?FarmPrinter $printer = null): View
    {
        // the files on the printer's disk moved to the printer's detail (FarmOrderController::printer, docs/AQ.md)
        return view('admin.farm.printer_edit', [
            'printer' => $printer ?? new FarmPrinter(['mode' => FarmPrinter::MODE_MANUAL, 'bed_x' => 250, 'bed_y' => 250, 'bed_z' => 250, 'nozzle_mm' => 0.4, 'time_factor' => 1, 'weight_factor' => 1, 'enabled' => true, 'machine_profile' => 'machine.json', 'process_profiles' => ['draft' => 'process_draft.json', 'standard' => 'process_standard.json', 'fine' => 'process_fine.json']]),
            'agents' => FarmAgent::whereNull('revoked_at')->orderBy('name')->get(),
            'farms' => Farm::orderBy('sort')->orderBy('id')->get(),
            'colors' => FarmColor::with('material')->where('enabled', true)->get()->sortBy(fn ($c) => [$c->material->sort, $c->sort])->values(),
            'materials' => FarmMaterial::orderBy('sort')->get(),   // for a spool that is not in the catalogue yet (a new colour of a known kind)
            'makers' => $this->makers(),
            'calibration' => $printer ? ($this->calibration()[$printer->id] ?? null) : null,
        ]);
    }

    /**
     * Every slot of every machine on one page: what is loaded after a spool change, written once instead of printer by
     * printer. "Předvyplnit podle rozpisu" takes the planned layout (database/data/farm_spool_plan.json); the admin
     * checks it against the machines and saves.
     */
    public function loadSlots(): View
    {
        $colors = FarmColor::with('material')->where('enabled', true)->get()->sortBy(fn ($c) => [$c->material->sort, $c->sort, $c->name])->values();
        $byCode = $colors->keyBy('code');
        $plan = [];
        foreach ((array) json_decode((string) @file_get_contents(database_path('data/farm_spool_plan.json')), true) as $key => $slots) {
            if (! is_array($slots)) {
                continue;
            }
            foreach ($slots as $i => $want) {
                // a catalogue code, or "KIND|name" for a spool whose code the plan does not know
                $color = $byCode->get($want) ?? (str_contains((string) $want, '|') ? $colors->first(fn ($c) => strtoupper($c->material->code) === strtoupper(strtok((string) $want, '|')) && mb_strtolower($c->name) === mb_strtolower((string) strtok('|'))) : null);
                $plan[$key][$i] = ['want' => $want, 'id' => $color?->id, 'label' => $color ? $color->name.' · '.$color->material->label() : null];
            }
        }

        return view('admin.farm.slots', [
            'printers' => FarmPrinter::with(['slots.color.material'])->where('enabled', true)->orderBy('id')->get(),
            'colors' => $colors,
            'plan' => $plan,
        ]);
    }

    public function saveSlots(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'slots' => ['required', 'array', 'max:40'],
            'slots.*' => ['array', 'max:16'],
            'slots.*.*.color' => ['nullable', 'exists:farm_colors,id'],
            'slots.*.*.remaining_g' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'slots.*.*.enabled' => ['nullable', 'boolean'],
        ]);
        $changed = 0;
        $notices = [];
        // the changer rule for every machine first, so a refusal at one slot leaves no machine half saved
        foreach ($data['slots'] as $printerId => $slots) {
            if ($printer = FarmPrinter::find((int) $printerId)) {
                [$data['slots'][$printerId], $said] = $this->manualOnlyRule($printer, $printer->mode, $slots, "slots.$printerId.%d.color");
                array_push($notices, ...$said);
            }
        }
        foreach ($data['slots'] as $printerId => $slots) {
            $printer = FarmPrinter::find((int) $printerId);
            if (! $printer) {
                continue;
            }
            foreach ($slots as $index => $s) {
                $slot = $printer->slots()->firstOrNew(['slot' => (int) $index]);
                $before = [$slot->farm_color_id, (float) $slot->remaining_g, (bool) $slot->enabled];
                $slot->fill(['farm_color_id' => $s['color'] ?: null, 'remaining_g' => (float) ($s['remaining_g'] ?? 0), 'enabled' => ! empty($s['enabled']) && ! empty($s['color'])]);
                if ($before !== [$slot->farm_color_id, (float) $slot->remaining_g, (bool) $slot->enabled] || ! $slot->exists) {
                    $changed++;
                }
                $slot->save();
            }
        }
        app(ProfileLibrary::class)->sync();
        // a piece of a trophy series that waited for a spool goes on once it is refilled here (docs/AX.md §21)
        $goes = app(TrophyFilament::class)->recheck();
        // the filaments of one machine saved on its detail (docs/AQ.md) come back to that detail
        $detail = $request->filled('back_printer') ? FarmPrinter::find($request->integer('back_printer')) : null;
        $to = $detail ? redirect()->to(route('admin.farm.printers.show', $detail).'#slots') : redirect()->route('admin.farm.printers');

        return $to->with('status', __('farm.admin.slots_saved', ['n' => $changed]).($goes > 0 ? ' Kusy sérií trofejí, které čekaly na filament a pokračují: '.$goes.'.' : ''))->with('error', $notices ? implode(' ', $notices) : null);
    }

    /**
     * One filament (docs/AQ.md): a colour of the catalogue, i.e. the spool that sits in a printer. Its own values are
     * edited here (saveColor); what belongs to its kind – temperatures, the slicer profile and its overrides, the price
     * per gram, manual_only, the note – is the kind's own form (saveMaterial), shown here because it is what this
     * filament prints with; what a machine adds is a row of "Ladění" and is only linked.
     */
    public function filament(FarmColor $color): View
    {
        $color->load(['material', 'slots.printer.slots']);
        $kind = $color->material;
        $rows = FarmPrinterMaterial::with('printer')->where('farm_material_id', $kind->id)
            ->where(fn ($q) => $q->whereNull('farm_color_id')->orWhere('farm_color_id', $color->id))->get()
            ->sortBy(fn (FarmPrinterMaterial $r) => [$r->farm_printer_id, $r->farm_color_id ? 1 : 0])->values();

        return view('admin.farm.filament', [
            'color' => $color,
            'kind' => $kind,
            'kindColors' => $kind->colors()->count(),
            'materials' => FarmMaterial::orderBy('sort')->get(),
            'makers' => $this->makers(),
            'rows' => $rows,
            // printers that hold this spool and have no row of its own yet: "založit vlastní řádek cívky"
            'spoolless' => $color->slots->map->printer->filter()->unique('id')->reject(fn (FarmPrinter $p) => $rows->contains(fn ($r) => $r->farm_printer_id === $p->id && $r->farm_color_id))->values(),
        ]);
    }

    /** Where a save of a colour returns: to the filament's detail when the form came from there. */
    private function backToFilament(Request $request, FarmColor $color): ?RedirectResponse
    {
        return $request->input('back') === 'filament' ? redirect()->route('admin.farm.colors.show', $color)->with('status', __('farm.admin.saved')) : null;
    }

    // ── farms: the places the printers stand at (docs/AQ.md) ─────────────────
    public function farms(): View
    {
        return view('admin.farm.farms', ['farms' => Farm::withCount('printers')->orderBy('sort')->orderBy('id')->get()]);
    }

    public function saveFarm(Request $request, ?Farm $farm = null): RedirectResponse
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'regex:/^[A-Z][A-Z0-9]{0,7}$/', Rule::unique('farms', 'code')->ignore($farm?->id)],
            'name' => ['required', 'string', 'max:80'],
            'street' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:80'],
            'zip' => ['nullable', 'string', 'max:16'],
            'country' => ['nullable', 'string', 'size:2'],
            'note' => ['nullable', 'string', 'max:500'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);
        $data['country'] = strtoupper((string) ($data['country'] ?? '')) ?: 'CZ';
        $data['sort'] = (int) ($data['sort'] ?? 100);
        $data['enabled'] = $request->boolean('enabled');
        ($farm ?? new Farm)->fill($data)->save();

        return redirect()->route('admin.farm.farms')->with('status', __('farm.admin.saved'));
    }

    /**
     * The rule of kinds that break in the filament changer (FarmMaterial::manual_only), applied to the slot rows about
     * to be saved on a machine that runs (or is about to run) through the agent: a colour of such a kind newly put into
     * a slot is refused at that slot ("put it into a printer in manual mode"); one that already sat there – the machine
     * was switched from manual to the agent, or the kind got its flag after the spool was loaded – stays in the slot
     * but switched off, and the notice names it, so the operator moves the spool. A manual machine takes anything.
     *
     * @param  array<int|string, array<string, mixed>>  $rows  slot index → color, remaining_g, enabled
     * @param  string  $field  the request field of a slot's colour, with %d for the slot index (the validation error)
     * @return array{0: array<int|string, array<string, mixed>>, 1: list<string>} the rows (enabled cleared where needed) and the notices
     *
     * @throws ValidationException
     */
    private function manualOnlyRule(FarmPrinter $printer, string $mode, array $rows, string $field): array
    {
        // shared with the card of a spool read from an e-shop (FilamentFromShop::save), so both doors apply the one rule
        return SlotRules::manualOnly($printer, $mode, $rows, $field, $printer->withoutChanger());
    }

    /**
     * The switch "the changer (ACE) is attached" of one printer (docs/AL.md §24), one click on its detail. Off: only the
     * directly fed spool in position 1 is offered and printed, one colour a print; the rows of the other positions stay
     * untouched and count again when the switch goes back on. Only a machine whose changer comes off has the switch
     * (FarmPrinter::hasDetachableChanger). Nothing else sets it: what the printer itself reports is only shown next to it.
     */
    public function setChanger(Request $request, FarmPrinter $printer): RedirectResponse
    {
        $attached = $request->boolean('attached');
        $back = redirect()->to(route('admin.farm.printers.show', $printer).'#slots');
        if (! $attached && ! $printer->hasDetachableChanger()) {
            return $back->with('error', __('farm.admin.changer.not_here', ['printer' => $printer->name]));
        }
        $printer->update(['changer_attached' => $attached]);
        $notices = [];
        if ($attached && $printer->isAgentDriven()) {
            // the spool fed straight into the head is a position of the changer again: a kind that breaks in it is switched
            // off there and named, as SlotRules::manualOnly does when a manual machine goes over to the agent
            foreach ($printer->slots()->with('color.material')->where('enabled', true)->get() as $slot) {
                if ($slot->color?->material?->isManualOnly()) {
                    $slot->update(['enabled' => false]);
                    $notices[] = __('farm.admin.manual_only_disabled', ['n' => (int) $slot->slot + 1, 'color' => $slot->color->fullLabel(), 'printer' => $printer->name]);
                }
            }
        }
        if (! $attached && ($waiting = $printer->ordersWaitingForChanger())->isNotEmpty()) {
            $notices[] = __('farm.admin.changer.orders_wait', ['orders' => $waiting->map(fn ($o) => $o->number ?: '#'.$o->id)->implode(', ')]);
        }

        return $back->with('status', __($attached ? 'farm.admin.changer.now_on' : 'farm.admin.changer.now_off', ['printer' => $printer->name]))
            ->with('error', $notices ? implode(' ', $notices) : null);
    }

    /** Every maker named so far, ours first: the suggestions under the "výrobce" fields. */
    private function makers(): array
    {
        return collect([FarmMaterial::DEFAULT_MAKER])
            ->merge(FarmMaterial::query()->pluck('manufacturer'))->merge(FarmColor::query()->whereNotNull('manufacturer')->pluck('manufacturer'))
            ->map(fn ($m) => trim((string) $m))->filter()->unique()->values()->all();
    }

    public function savePrinter(Request $request, ?FarmPrinter $printer = null): RedirectResponse
    {
        // the code as the customer reads it: upper case; empty = the one the name suggests (FarmPrinter::suggestCode)
        $request->merge(['code' => strtoupper(trim((string) $request->input('code'))) ?: null]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'code' => ['nullable', 'regex:'.FarmPrinter::CODE_PATTERN, Rule::unique('farm_printers', 'code')->ignore($printer?->id)],
            'model' => ['required', 'string', 'max:80'],
            'key' => ['required', 'alpha_dash', 'max:40', Rule::unique('farm_printers', 'key')->ignore($printer?->id)],
            'farm_agent_id' => ['nullable', 'exists:farm_agents,id'],
            'farm_id' => ['nullable', 'exists:farms,id'],   // the place the machine stands at (docs/AQ.md)
            'mode' => ['required', 'in:manual,agent'],
            'enabled' => ['nullable', 'boolean'],
            'bed_x' => ['required', 'numeric', 'min:50', 'max:1000'],
            'bed_y' => ['required', 'numeric', 'min:50', 'max:1000'],
            'bed_z' => ['required', 'numeric', 'min:50', 'max:1000'],
            'nozzle_mm' => ['required', 'numeric', 'min:0.1', 'max:2'],
            'machine_profile' => ['required', 'string', 'max:120'],
            'process_profiles' => ['required', 'json'],
            'machine_overrides' => ['nullable', 'json'],
            'process_overrides' => ['nullable', 'json'],
            'bed_type' => ['nullable', Rule::in(array_keys(FarmPrinter::BED_TYPES))],
            'time_factor' => ['required', 'numeric', 'min:0.1', 'max:10'],
            'weight_factor' => ['required', 'numeric', 'min:0.1', 'max:10'],
            'hourly_rate' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'timelapse' => ['nullable', 'array'],
            'timelapse.mode' => ['nullable', Rule::in(FarmPrinter::TIMELAPSE_MODES)],
            'timelapse.park_x' => ['nullable', 'numeric', 'min:-50', 'max:1100'],
            'timelapse.park_y' => ['nullable', 'numeric', 'min:-50', 'max:1100'],
            'timelapse.dwell_ms' => ['nullable', 'integer', 'min:300', 'max:5000'],
            'timelapse.lift_mm' => ['nullable', 'numeric', 'min:0.2', 'max:5'],
            'timelapse.travel_mm_s' => ['nullable', 'numeric', 'min:50', 'max:600'],
            'timelapse.crop_x' => ['nullable', 'integer', 'min:0', 'max:8000'],
            'timelapse.crop_y' => ['nullable', 'integer', 'min:0', 'max:8000'],
            'timelapse.crop_size' => ['nullable', 'integer', 'min:100', 'max:8000'],
            'timelapse.sync' => ['nullable', 'boolean'],
            'slots' => ['nullable', 'array', 'max:16'],
            'slots.*.color' => ['nullable', function (string $attr, mixed $value, \Closure $fail) {
                if ($value !== 'new' && ! FarmColor::whereKey($value)->exists()) {
                    $fail(__('validation.exists', ['attribute' => $attr]));
                }
            }],
            'slots.*.remaining_g' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'slots.*.enabled' => ['nullable', 'boolean'],
            'slots.*.label' => ['nullable', 'string', 'max:40'],   // the position's name for the operator; empty = the model's (SpoolPositions)
            // a spool that is not in the catalogue yet: a new colour of a known kind, made right here
            'slots.*.new' => ['nullable', 'array'],
            'slots.*.new.name' => ['nullable', 'string', 'max:80'],
            'slots.*.new.name_en' => ['nullable', 'string', 'max:80'],
            'slots.*.new.material' => ['nullable', 'exists:farm_materials,id'],
            'slots.*.new.manufacturer' => ['nullable', 'string', 'max:80'],
            'slots.*.new.hex' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'slots.*.new.photo' => ['nullable', 'image', 'max:8192'],
        ]);
        if ($data['mode'] === FarmPrinter::MODE_AGENT && empty($data['farm_agent_id'])) {
            throw ValidationException::withMessages(['farm_agent_id' => __('farm.admin.agent_needed')]);
        }
        foreach ($data['slots'] ?? [] as $index => $s) {
            if (($s['color'] ?? null) !== 'new') {
                continue;
            }
            if (trim((string) ($s['new']['name'] ?? '')) === '' || empty($s['new']['material'])) {
                throw ValidationException::withMessages(["slots.$index.new.name" => __('farm.admin.new_color_needs')]);
            }
            // a new colour of a kind that breaks in the changer is not even created for a machine run by the agent (but for the
            // directly fed spool of one whose changer is off, docs/AL.md §24)
            if ($data['mode'] === FarmPrinter::MODE_AGENT && ! ($printer?->withoutChanger() && (int) $index === FarmPrinter::DIRECT_SLOT) && ($newKind = FarmMaterial::find((int) $s['new']['material']))?->isManualOnly()) {
                throw ValidationException::withMessages(["slots.$index.color" => __('farm.admin.manual_only_refused', ['color' => $newKind->label().', '.trim((string) $s['new']['name']), 'printer' => $data['name']])]);
            }
            $data['slots'][$index]['color'] = $this->newColor($request, $s['new'], (int) $index)->id;
        }
        [$data['slots'], $notices] = $this->manualOnlyRule($printer ?? new FarmPrinter(['name' => $data['name']]), $data['mode'], $data['slots'] ?? [], 'slots.%d.color');
        foreach (['process_profiles', 'machine_overrides', 'process_overrides'] as $json) {
            $data[$json] = isset($data[$json]) && $data[$json] !== '' ? json_decode($data[$json], true) : null;
        }
        if (! empty($data['bed_type'])) {
            // the plate is a process setting (curr_bed_type); the select is the easy way to change it after a swap
            $data['process_overrides'] = ['curr_bed_type' => $data['bed_type']] + (array) $data['process_overrides'];
        }
        unset($data['bed_type']);
        $slots = $data['slots'] ?? [];
        unset($data['slots']);
        $data['enabled'] = $request->boolean('enabled');
        if (array_key_exists('timelapse', $data)) {
            // numbers as numbers; an empty field falls back to the default (FarmPrinter::timelapseSettings)
            $data['timelapse'] = collect((array) $data['timelapse'])->map(fn ($v, $k) => $v === null || $v === '' ? null : ($k === 'mode' ? $v : $v + 0))->all();
        }

        $data['code'] ??= FarmPrinter::suggestCode($data['name'], FarmPrinter::when($printer?->id, fn ($q, $id) => $q->whereKeyNot($id))->whereNotNull('code')->pluck('code')->all());
        $printer = $printer ?? new FarmPrinter;
        $printer->fill($data)->save();
        if ($printer->withoutChanger() && ! $printer->hasDetachableChanger()) {
            // the machine got another slicer profile (a Kobra X, a tool changer): it has no changer to take off, the switch is on again
            $printer->update(['changer_attached' => true]);
        }
        foreach ($slots as $index => $s) {
            $printer->slots()->updateOrCreate(['slot' => (int) $index], [
                'farm_color_id' => $s['color'] ?? null, 'remaining_g' => (float) ($s['remaining_g'] ?? 0), 'enabled' => ! empty($s['enabled']) && ! empty($s['color']),
                'label' => trim((string) ($s['label'] ?? '')) ?: null,
            ]);
        }
        app(ProfileLibrary::class)->sync();

        return redirect()->route('admin.farm.printers')->with('status', __('farm.admin.saved'))->with('error', $notices ? implode(' ', $notices) : null);
    }

    /**
     * The colour an admin types in at a slot while loading a spool that the catalogue does not know: name (Czech,
     * English if given), kind, maker, hex and photo if given. It is offered at once (enabled, in stock) and prints
     * with its kind's settings until it gets its own (/admin/farm/tuning or the colour's print_overrides).
     */
    private function newColor(Request $request, array $new, int $slot): FarmColor
    {
        $kind = FarmMaterial::findOrFail((int) $new['material']);
        $maker = trim((string) ($new['manufacturer'] ?? ''));
        $color = new FarmColor([
            'farm_material_id' => $kind->id, 'name' => trim((string) $new['name']), 'name_en' => trim((string) ($new['name_en'] ?? '')) ?: null,
            'manufacturer' => $maker !== '' && $maker !== $kind->maker() ? $maker : null,
            'hex' => strtolower((string) ($new['hex'] ?? '')) ?: ColorCatalog::UNSET_HEX, 'enabled' => true, 'in_stock' => true, 'sort' => 100,
        ]);
        $color->code = ColorCatalog::codeFor($kind, $color->name_en ?: $color->name, $maker ?: null);
        if ($photo = $request->file("slots.$slot.new.photo")) {
            $color->photo_path = $photo->storeAs('farm/colors', Str::uuid().'.'.$photo->extension(), 'public');
            $color->photo_source = FarmColor::PHOTO_UPLOAD;
        }
        $color->save();

        return $color;
    }

    /**
     * Measured ÷ estimated over finished prints of each printer: the factor that would have made the estimates right.
     *
     * @return array<int, array{n: int, time: float|null, weight: float|null}>
     */
    private function calibration(): array
    {
        $out = [];
        $orders = FarmOrder::whereIn('status', [FarmOrder::STATUS_DONE, FarmOrder::STATUS_HANDED_OVER])->whereNotNull('farm_printer_id')
            ->where(fn ($q) => $q->whereNotNull('actual_minutes')->orWhereNotNull('actual_grams'))
            ->where('stats_estimated', false)   // numbers the printer never gave (estimated from the clock and the slice) would only echo the estimate
            ->latest('id')->limit(500)->get();
        foreach ($orders->groupBy('farm_printer_id') as $printerId => $rows) {
            $t = $rows->filter(fn ($o) => $o->actual_minutes && $o->est_minutes);
            $w = $rows->filter(fn ($o) => $o->actual_grams && $o->est_grams);
            $out[(int) $printerId] = [
                'n' => $rows->count(),
                'time' => $t->count() ? round($t->sum('actual_minutes') / $t->sum('est_minutes'), 3) : null,
                'weight' => $w->count() ? round($w->sum('actual_grams') / $w->sum('est_grams'), 3) : null,
            ];
        }

        return $out;
    }

    // ── materials and colours ────────────────────────────────────────────────
    public function materials(Request $request): View
    {
        $materials = FarmMaterial::with(['colors' => fn ($q) => $q->orderBy('sort')])->orderBy('sort')->get();
        // ?copy=<kind> prefills the "new kind" form with that kind's profile, temperatures and price ("založit podle")
        $template = $request->integer('copy') ? $materials->firstWhere('id', $request->integer('copy'))?->copy() : null;
        $used = FarmColor::query()->whereIn('id', fn ($q) => $q->select('farm_color_id')->from('farm_printer_slots')->whereNotNull('farm_color_id'))->pluck('id')
            ->merge(FarmOrder::query()->whereNotNull('farm_color_id')->distinct()->pluck('farm_color_id'))
            ->merge(FarmOrder::query()->whereNotNull('second_color_id')->distinct()->pluck('second_color_id'))->map(fn ($id) => (int) $id)->unique()->flip();

        // photos of our prints waiting for the admin's yes as the pictures of their colours (ColorPhotoProposals, docs/AL.md §21.7)
        $proposals = ColorPhotoProposals::pending();

        return view('admin.farm.materials', [
            'materials' => $materials, 'template' => $template, 'makers' => $this->makers(),
            'usedColors' => $used, 'usedKinds' => FarmOrder::query()->distinct()->pluck('farm_material_id')->map(fn ($id) => (int) $id)->flip(),
            'proposals' => $proposals, 'pendingPhotos' => $proposals->flatten()->count(),
        ]);
    }

    /** "Použít": a photo of our print becomes the colour's photo (FarmColor::customerPhoto shows it to customers). */
    public function approveProposal(Request $request, FarmColorPhotoProposal $proposal, ColorPhotoProposals $proposals): RedirectResponse
    {
        if ($proposal->status !== FarmColorPhotoProposal::STATUS_PENDING) {
            return back()->with('error', __('farm.admin.shop.proposals.decided'));
        }
        $color = $proposals->approve($proposal, $request->user()?->id);

        return redirect()->route('admin.farm.materials')->withFragment('kind-'.$color->farm_material_id)->with('status', __('farm.admin.shop.proposals.approved', ['color' => $color->name]));
    }

    public function rejectProposal(Request $request, FarmColorPhotoProposal $proposal, ColorPhotoProposals $proposals): RedirectResponse
    {
        if ($proposal->status !== FarmColorPhotoProposal::STATUS_PENDING) {
            return back()->with('error', __('farm.admin.shop.proposals.decided'));
        }
        $proposals->reject($proposal, $request->user()?->id);

        return redirect()->route('admin.farm.materials')->withFragment('kind-'.$proposal->color?->farm_material_id)->with('status', __('farm.admin.shop.proposals.rejected'));
    }

    public function saveMaterial(Request $request, ?FarmMaterial $material = null): RedirectResponse
    {
        $maker = trim((string) $request->input('manufacturer', '')) ?: FarmMaterial::DEFAULT_MAKER;
        $request->merge(['code' => strtoupper(trim((string) $request->input('code', '')))]);   // the unique check sees the stored form
        $data = $request->validate([
            'code' => ['required', 'regex:/^[A-Za-z0-9+\-]+$/', 'max:20', Rule::unique('farm_materials', 'code')->where('finish', $request->input('finish', 'solid'))->where('manufacturer', $maker)->ignore($material?->id)],
            'finish' => ['required', Rule::in(FarmMaterial::FINISHES)],
            'name' => ['required', 'string', 'max:80'],
            'manufacturer' => ['nullable', 'string', 'max:80'],
            'filament_profile' => ['required', 'string', 'max:120'],
            'filament_overrides' => ['nullable', 'json'],
            'density' => ['required', 'numeric', 'min:0.5', 'max:5'],
            'nozzle_temp' => ['nullable', 'integer', 'min:150', 'max:350'],
            'nozzle_temp_first' => ['nullable', 'integer', 'min:150', 'max:350'],
            'bed_temp' => ['nullable', 'integer', 'min:0', 'max:150'],
            'price_per_gram' => ['required', 'numeric', 'min:0', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:500'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);
        $data['code'] = strtoupper($data['code']);
        $data['manufacturer'] = $maker;
        $data['filament_overrides'] = ! empty($data['filament_overrides']) ? json_decode($data['filament_overrides'], true) : null;
        $data['enabled'] = $request->boolean('enabled');
        // breaks in the changer: its colours only in the slots of manual printers (FarmPrinterSlot::kindFits)
        $data['manual_only'] = $request->boolean('manual_only');
        $kind = $material ?? new FarmMaterial;
        $kind->fill($data)->save();
        // a new kind (or a re-enabled one) gets its tuning row on every machine with the best known starting values
        app(ProfileLibrary::class)->sync();

        // the page arrives folded; the address names the kind just saved, so that one opens
        return redirect()->route('admin.farm.materials')->withFragment('kind-'.$kind->id)->with('status', __('farm.admin.saved'));
    }

    /** A kind goes only while no colour and no order points at it; otherwise the admin switches it off. */
    public function deleteMaterial(FarmMaterial $material): RedirectResponse
    {
        if ($usage = $material->usage()) {
            return back()->with('error', __('farm.admin.kind_in_use', ['kind' => $material->label(), 'where' => $this->usageText($usage)]));
        }
        $material->delete();   // its tuning rows (farm_printer_materials) go with it

        return redirect()->route('admin.farm.materials')->with('status', __('farm.admin.deleted', ['what' => $material->label()]));
    }

    /** A colour goes only while it is in no slot, no order and no tuning row; otherwise the admin switches it off. */
    public function deleteColor(FarmColor $color): RedirectResponse
    {
        if ($usage = $color->usage()) {
            return back()->with('error', __('farm.admin.color_in_use', ['color' => $color->name, 'where' => $this->usageText($usage)]));
        }
        if ($color->photo_path) {
            Storage::disk('public')->delete($color->photo_path);
        }
        $color->delete();

        return back()->with('status', __('farm.admin.deleted', ['what' => $color->name]));
    }

    private function usageText(array $usage): string
    {
        return collect($usage)->map(fn ($n, $k) => __('farm.admin.usage.'.$k, ['n' => $n]))->implode(', ');
    }

    /** "Fill hex and English names": what `php artisan farm:colors-fill` does, from the admin. */
    public function fillColors(ColorCatalog $catalog): RedirectResponse
    {
        $r = $catalog->fill();
        $lines = array_merge(
            array_map(fn ($x) => $x['code'].': '.$x['hex'].($x['note'] ? ' (zkontrolovat)' : ''), $r['hex']),
            array_map(fn ($x) => $x['code'].': '.$x['name'].' → '.$x['name_en'], $r['name_en']),
            array_map(fn ($x) => 'vynecháno '.$x['code'].': '.$x['why'], $r['skipped']),
        );

        return back()->with('status', sprintf('Doplněno: hex %d, anglický název %d, vynecháno %d.', count($r['hex']), count($r['name_en']), count($r['skipped'])))->with('color_report', array_slice($lines, 0, 300));
    }

    /** The catalogue from a spreadsheet: what `php artisan farm:import-colors` does; "preview" changes nothing. */
    public function importColors(Request $request, ColorCatalog $catalog): RedirectResponse
    {
        $request->validate(['csv' => ['required', 'file', 'max:2048']]);
        $dry = $request->boolean('preview');
        $r = $catalog->import($request->file('csv')->getRealPath(), $dry);
        $lines = array_merge(
            array_map(fn ($code) => 'nová '.$code, $r['created']),
            array_map(fn ($u) => 'změna '.$u['code'].': '.collect($u['changes'])->map(fn ($c, $k) => $k.' '.json_encode($c[0], JSON_UNESCAPED_UNICODE).' → '.json_encode($c[1], JSON_UNESCAPED_UNICODE))->implode(', '), $r['updated']),
            array_map(fn ($e) => 'chyba '.$e, $r['errors']),
        );

        return back()->with('status', ($dry ? 'Náhled importu (nic se nezměnilo): ' : 'Import: ').sprintf('nových %d, změněných %d, beze změny %d, chyb %d.', count($r['created']), count($r['updated']), $r['same'], count($r['errors'])))
            ->with('color_report', array_slice($lines, 0, 300));
    }

    public function saveColor(Request $request, ?FarmColor $color = null): RedirectResponse
    {
        $data = $request->validate([
            'farm_material_id' => ['required', 'exists:farm_materials,id'],
            'name' => ['required', 'string', 'max:80'],
            'name_en' => ['nullable', 'string', 'max:80'],
            'manufacturer' => ['nullable', 'string', 'max:80'],
            'code' => ['nullable', 'string', 'max:80'],
            'hex' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],   // empty or the grey default = "not known yet": farm:colors-fill reads it from the photo
            // plain, dual, triple or rainbow with the spool's real colours (docs/AL.md §27); a form without the field changes neither
            'pattern' => ['nullable', Rule::in(ColorPatterns::KINDS)],
            'hexes' => ['nullable', 'array', 'max:8'],
            'hexes.*' => ['regex:/^#[0-9a-fA-F]{6}$/'],
            'photo' => ['nullable', 'image', 'max:8192'],
            'remove_photo' => ['nullable', 'boolean'],
            'print_overrides' => ['nullable', 'json'],
            'test_notes' => ['nullable', 'string', 'max:2000'],
            'source_url' => ['nullable', 'string', 'max:500'],
            // the filament's detail (docs/AQ.md) writes the spool's own temperatures as numbers; they live in print_overrides
            'temps' => ['nullable', 'array'],
            'temps.nozzle_temp' => ['nullable', 'integer', 'min:150', 'max:350'],
            'temps.nozzle_temp_first' => ['nullable', 'integer', 'min:150', 'max:350'],
            'temps.bed_temp' => ['nullable', 'integer', 'min:0', 'max:150'],
        ]);
        $color = $color ?? new FarmColor;
        $kind = FarmMaterial::findOrFail((int) $data['farm_material_id']);
        // the shop page the spool was bought on (docs/AL.md §21.8): stored in its one normalised form, one colour per link
        if (array_key_exists('source_url', $data)) {
            $link = trim((string) $data['source_url']);
            $normalized = $link !== '' ? ShopFetcher::normalize($link) : null;
            if ($link !== '' && $normalized === null) {
                throw ValidationException::withMessages(['source_url' => __('farm.admin.shop.url_invalid')]);
            }
            if ($normalized !== null && FarmColor::where('source_url', $normalized)->where('id', '!=', (int) $color->id)->exists()) {
                throw ValidationException::withMessages(['source_url' => __('farm.admin.shop.url_taken')]);
            }
            $color->source_url = $normalized;
        }
        $maker = trim((string) ($data['manufacturer'] ?? ''));
        $overrides = ! empty($data['print_overrides']) ? json_decode($data['print_overrides'], true) : null;
        if ($request->has('temps')) {
            // the three number fields win over the same keys in the JSON; an empty field = the kind's temperature
            $overrides = array_diff_key((array) $overrides, array_flip(FarmColor::TEMP_KEYS));
            foreach (FarmColor::TEMP_KEYS as $k) {
                if ((int) ($data['temps'][$k] ?? 0) > 0) {
                    $overrides[$k] = (int) $data['temps'][$k];
                }
            }
            $overrides = $overrides ?: null;
        }
        $color->fill(['farm_material_id' => $kind->id, 'name' => $data['name'], 'name_en' => $data['name_en'] ?? null, 'code' => $data['code'] ?? null,
            'manufacturer' => $maker !== '' && $maker !== $kind->maker() ? $maker : null,   // the kind's maker is not repeated on every colour
            'hex' => strtolower($data['hex'] ?? ColorCatalog::UNSET_HEX), 'enabled' => $request->boolean('enabled'), 'in_stock' => $request->boolean('in_stock', true),
            'print_overrides' => $overrides, 'test_notes' => $data['test_notes'] ?? null]);
        if ($request->has('pattern')) {
            $pattern = (string) ($data['pattern'] ?? ColorPatterns::SOLID);
            [$kept, $stops] = ColorPatterns::clean($pattern, array_values((array) ($data['hexes'] ?? [])));
            // a dual needs exactly 2 colours, a triple 3, a rainbow 3 to 8
            if ($pattern !== ColorPatterns::SOLID && $kept === ColorPatterns::SOLID) {
                throw ValidationException::withMessages(['hexes' => __('farm.pattern_admin.bad.'.$pattern)]);
            }
            $color->fill(['pattern' => $kept, 'hexes' => $stops]);
        }
        if (! $color->code) {
            $color->code = ColorCatalog::codeFor($kind, $color->name_en ?: $color->name, $maker ?: null);
        }
        if (($request->boolean('remove_photo') || $request->hasFile('photo')) && $color->photo_path) {
            Storage::disk('public')->delete($color->photo_path);
            $color->photo_path = null;
            $color->photo_source = null;
        }
        if ($request->hasFile('photo')) {
            // where the photo came from: the admin's upload is ours and customers see it (FarmColor::customerPhoto, docs/AL.md §21)
            $color->photo_path = $request->file('photo')->storeAs('farm/colors', Str::uuid().'.'.$request->file('photo')->extension(), 'public');
            $color->photo_source = FarmColor::PHOTO_UPLOAD;
        }
        $color->save();
        if ($back = $this->backToFilament($request, $color)) {
            return $back;
        }

        // back to the folded page with this colour's kind open (the address names it)
        return redirect()->route('admin.farm.materials')->withFragment('kind-'.$kind->id)->with('status', __('farm.admin.saved'));
    }

    // ── settings ─────────────────────────────────────────────────────────────
    public function settings(FarmSettings $settings): View
    {
        return view('admin.farm.settings', ['settings' => $settings->all()]);
    }

    public function saveSettings(Request $request, FarmSettings $settings): RedirectResponse
    {
        $data = $request->validate([
            'max_upload_mb' => ['required', 'integer', 'min:1', 'max:500'],
            'daily_slices_per_user' => ['required', 'integer', 'min:0', 'max:1000'],
            'min_model_mm' => ['required', 'numeric', 'min:0', 'max:100'],
            'bed_margin_mm' => ['required', 'numeric', 'min:0', 'max:50'],
            'hourly_rate' => ['required', 'numeric', 'min:0'],
            'fixed_fee' => ['required', 'numeric', 'min:0'],
            'min_price' => ['required', 'numeric', 'min:0'],
            'vat_percent' => ['required', 'numeric', 'min:0', 'max:50'],
            'rounding' => ['required', 'numeric', 'min:0', 'max:1000'],
            'topup_amounts' => ['required', 'string', 'max:120'],
            // giant statues (docs/AW.md): the machine they are cut for (empty = the biggest plate) and the price a deposit starts at
            'giant_bed' => ['nullable', 'string', 'max:40', 'exists:farm_printers,key'],
            'giant_deposit_from' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'giant_inquiry_from' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'topup_min' => ['required', 'integer', 'min:1'],
            'topup_max' => ['required', 'integer', 'gte:topup_min'],
            'generation_price' => ['required', 'numeric', 'min:0', 'max:10000'],
            'changeover_minutes' => ['required', 'integer', 'min:0', 'max:600'],
            'offline_after_seconds' => ['required', 'integer', 'min:30', 'max:3600'],
            'terms_version' => ['required', 'string', 'max:20'],
            'admin_email' => ['nullable', 'email'],
            'alert_email' => ['nullable', 'email'],   // the watch (docs/AU.md)
            'qualities' => ['required', 'json'],
            'strengths' => ['required', 'json'],
            'statue_prices' => ['nullable', 'json', $this->pairsRule('Pevné ceny sošek: seznam dvojic [do mm, cena Kč] s kladnými čísly, nebo [].')],
            'letter_return' => ['nullable', 'string', 'max:200'],
            'letter' => ['nullable', 'array:CZK,EUR,max_g,packaging_g,thickness_mm,mid_mm,long_mm,max_copies'],
            'letter.CZK' => ['required_with:letter', 'numeric', 'min:0', 'max:1000'], 'letter.EUR' => ['required_with:letter', 'numeric', 'min:0', 'max:100'],
            'letter.max_g' => ['required_with:letter', 'numeric', 'min:1', 'max:1000'], 'letter.packaging_g' => ['required_with:letter', 'numeric', 'min:0', 'max:500'],
            'letter.thickness_mm' => ['required_with:letter', 'numeric', 'min:1', 'max:50'], 'letter.mid_mm' => ['required_with:letter', 'numeric', 'min:10', 'max:400'],
            'letter.long_mm' => ['required_with:letter', 'numeric', 'min:10', 'max:500'], 'letter.max_copies' => ['required_with:letter', 'integer', 'min:1', 'max:50'],
            'charm_prices' => ['nullable', 'json', $this->pairsRule('Pásma klíčenek: seznam dvojic [do mm, cena Kč] s kladnými čísly, nebo prázdné pole.', true)],
            // a series of trophies (docs/AX.md §19): the price of one piece by the height of its figure
            'trophy_series_prices' => ['nullable', 'json', $this->pairsRule('Ceny kusu série trofejí: seznam dvojic [do mm výšky figury, cena Kč] s kladnými čísly, nebo [].')],
            // the home page's router (docs/AN.md §22): an empty date takes the Christmas line off the page
            'christmas_deadline' => ['nullable', 'date_format:Y-m-d'],
            'intake_reply_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'shorts_publish_hour' => ['required', 'date_format:H:i'],
            // the partner programme and the discount codes (docs/AT.md)
            'affiliate_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'affiliate_cookie_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'affiliate_payout_min_czk' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'affiliate_payout_day' => ['nullable', 'integer', 'min:1', 'max:28'],
            // the state of the service (FarmState): one of three, with the day printing starts again and a note per language
            'farm_state' => ['nullable', 'in:'.implode(',', FarmState::ALL)],
            'farm_pause_until' => ['nullable', 'date_format:Y-m-d'],
            'farm_pause_note' => ['nullable', 'array'],
            'farm_pause_note.*' => ['nullable', 'string', 'max:300'],
        ]);
        if ($request->has('christmas_deadline')) {
            $data['christmas_deadline'] = (string) ($data['christmas_deadline'] ?? '');
        }
        if (! isset($data['intake_reply_hours'])) {
            unset($data['intake_reply_hours']);
        }
        $data['topup_amounts'] = array_values(array_filter(array_map('intval', preg_split('/[\s,;]+/', $data['topup_amounts']))));
        $data['qualities'] = json_decode($data['qualities'], true);
        $data['strengths'] = json_decode($data['strengths'], true);
        // a form without the box (an older one) keeps the tiers; "[]" switches the fixed prices off
        if (isset($data['statue_prices'])) {
            $data['statue_prices'] = json_decode($data['statue_prices'], true);
        } else {
            unset($data['statue_prices']);
        }
        // the bands of a trophy series: "[]" = no band (every series goes to an inquiry); a form without the box keeps them
        if (isset($data['trophy_series_prices'])) {
            $data['trophy_series_prices'] = json_decode($data['trophy_series_prices'], true);
        } else {
            unset($data['trophy_series_prices']);
        }
        // the charm bands: an empty box = no bands (the computed price); a form without the box keeps them
        if ($request->has('charm_prices')) {
            $data['charm_prices'] = json_decode((string) ($data['charm_prices'] ?? '[]'), true) ?: [];
        } else {
            unset($data['charm_prices']);
        }
        // a form without the boxes keeps both
        if ($request->has('giant_bed')) {
            $data['giant_bed'] = (string) ($data['giant_bed'] ?? '');
        } else {
            unset($data['giant_bed']);
        }
        if (! isset($data['giant_inquiry_from'])) {
            unset($data['giant_inquiry_from']);
        } else {
            $data['giant_inquiry_from'] = (float) $data['giant_inquiry_from'];
        }
        if (! isset($data['giant_deposit_from'])) {
            unset($data['giant_deposit_from']);
        } else {
            $data['giant_deposit_from'] = (float) $data['giant_deposit_from'];
        }
        // the letter: an older form without the boxes keeps the numbers and the address
        if ($request->has('letter_return')) {
            $data['letter_return'] = (string) ($data['letter_return'] ?? '');
        } else {
            unset($data['letter_return']);
        }
        if (isset($data['letter'])) {
            $data['letter'] = array_map('floatval', $data['letter']);
        } else {
            unset($data['letter']);
        }
        $data['require_approval'] = $request->boolean('require_approval');
        $data['auto_reprint_start'] = $request->boolean('auto_reprint_start');
        $data['marketplace'] = $request->boolean('marketplace');
        // one choice of three; a form without it (the old checkbox alone) is open or closed by `farm_open` and keeps a pause
        // only while the farm stays open. `farm_open` is written with the state: closed = off, open and paused = on
        $state = $data['farm_state'] ?? ($request->boolean('farm_open') ? ($settings->get('farm_state') === FarmState::PAUSED ? FarmState::PAUSED : FarmState::OPEN) : FarmState::CLOSED);
        $data['farm_state'] = $state;
        $data['farm_open'] = $state !== FarmState::CLOSED;
        if ($request->has('farm_pause_until')) {
            $data['farm_pause_until'] = (string) ($data['farm_pause_until'] ?? '');
        } else {
            unset($data['farm_pause_until']);
        }
        if ($request->has('farm_pause_note')) {
            $data['farm_pause_note'] = collect(['cs', 'en', 'es'])->mapWithKeys(fn ($l) => [$l => trim((string) ($request->input('farm_pause_note.'.$l) ?? ''))])->all();
        } else {
            unset($data['farm_pause_note']);
        }
        $data['farm_public'] = $request->boolean('farm_public');
        $data['video_prices'] = $request->boolean('video_prices');
        $data['affiliate_enabled'] = $request->boolean('affiliate_enabled');
        $data['promo_codes_enabled'] = $request->boolean('promo_codes_enabled');
        foreach (['affiliate_percent', 'affiliate_cookie_days', 'affiliate_payout_min_czk', 'affiliate_payout_day'] as $key) {
            if (! isset($data[$key])) {
                unset($data[$key]);   // an empty box keeps the number as it was
            }
        }
        $data['eshop_photos_public'] = $request->boolean('eshop_photos_public');
        // which events the operator is mailed about (OrderFlow::alertAdmin); a box left empty switches that kind off
        foreach (OrderFlow::ADMIN_KINDS as $kind) {
            $data['notify_'.$kind] = $request->boolean('notify_'.$kind);
        }
        $data['delivery_modes'] = array_values(array_intersect(['packeta_point', 'packeta_home', 'letter', 'pickup', 'individual'], (array) $request->input('delivery_modes', []))) ?: ['packeta_point', 'packeta_home'];
        foreach ($data as $key => $value) {
            $settings->set($key, $value);
        }

        return back()->with('status', __('farm.admin.saved'));
    }

    /** A list of [up to mm, price] pairs with positive numbers; `$emptyOk` also takes an empty box. */
    private function pairsRule(string $message, bool $emptyOk = false): \Closure
    {
        return function ($attr, $value, $fail) use ($message, $emptyOk) {
            if ($emptyOk && trim((string) $value) === '') {
                return;
            }
            $list = json_decode((string) $value, true);
            $ok = is_array($list) && array_is_list($list);
            foreach ($ok ? $list : [] as $pair) {
                $ok = $ok && is_array($pair) && array_is_list($pair) && count($pair) === 2 && is_numeric($pair[0]) && is_numeric($pair[1]) && $pair[0] > 0 && $pair[1] > 0;
            }
            if (! $ok) {
                $fail($message);
            }
        };
    }

    // ── agents ───────────────────────────────────────────────────────────────
    public function agents(): View
    {
        return view('admin.farm.agents', ['agents' => FarmAgent::with('printers')->orderBy('id')->get()]);
    }

    public function createAgent(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        [$agent, $token] = FarmAgent::issue($data['name']);

        return back()->with('agent_token', ['name' => $agent->name, 'token' => $token]);
    }

    public function rotateAgent(FarmAgent $agent): RedirectResponse
    {
        return back()->with('agent_token', ['name' => $agent->name, 'token' => $agent->rotateToken()]);
    }

    public function revokeAgent(FarmAgent $agent): RedirectResponse
    {
        $agent->update(['revoked_at' => now()]);

        return back()->with('status', __('farm.admin.saved'));
    }

    // ── credit corrections ───────────────────────────────────────────────────
    public function credit(Request $request, Wallet $wallet): View
    {
        $user = $request->query('email') ? User::where('email', $request->query('email'))->first() : null;

        return view('admin.farm.credit', [
            'user' => $user,
            'email' => (string) $request->query('email', ''),
            'balance' => $user ? $wallet->balance($user) : null,
            'transactions' => $user ? CreditTransaction::where('user_id', $user->id)->latest('id')->limit(50)->get() : collect(),
        ]);
    }

    public function adjustCredit(Request $request, Wallet $wallet): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'exists:users,id'], 'amount' => ['required', 'numeric', 'not_in:0', 'min:-100000', 'max:100000'], 'note' => ['required', 'string', 'max:300']]);
        $wallet->adjust(User::findOrFail($data['user_id']), (float) $data['amount'], $data['note'], $request->user()->id);

        return back()->with('status', __('farm.admin.saved'));
    }

    /** Another currency for an account: only an admin, only while the account holds nothing. */
    public function accountCurrency(Request $request, Wallet $wallet): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'exists:users,id'], 'currency' => ['required', 'in:CZK,EUR']]);
        try {
            $wallet->changeCurrency(User::findOrFail($data['user_id']), $data['currency']);
        } catch (\DomainException) {
            return back()->with('error', __('farm.admin.currency_locked'));
        }

        return back()->with('status', __('farm.admin.saved'));
    }
}
