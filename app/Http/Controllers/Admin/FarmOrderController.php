<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Affiliate\Affiliates;
use App\Domain\Farm\CardRefunds;
use App\Domain\Farm\Dispatcher;
use App\Domain\Farm\FarmRefusal;
use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\GcodeSlot;
use App\Domain\Farm\GiantPrints;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\PrinterFiles;
use App\Domain\Farm\PrinterStatus;
use App\Domain\Farm\PrintPhotos;
use App\Domain\Farm\PrintProfile;
use App\Domain\Farm\PrintSettings;
use App\Domain\Farm\TrophyFilament;
use App\Domain\Farm\Wallet;
use App\Engines\Shipping\Parcel;
use App\Engines\Shipping\ShippingCarrier;
use App\Engines\Shipping\ShippingFailed;
use App\Http\Controllers\Controller;
use App\Jobs\AddFinishPhotoToVideo;
use App\Jobs\ComposePrintPhoto;
use App\Models\FarmColor;
use App\Models\FarmCommand;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrintJob;
use App\Models\PaymentRefund;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Farm operator's desk: printers with their queues, orders, manual state changes, measured values after a print. */
class FarmOrderController extends Controller
{
    public function __construct(private readonly OrderFlow $flow, private readonly Dispatcher $dispatcher, private readonly FarmSettings $settings) {}

    /**
     * "Tiskárny a fronta": the short list (docs/AQ.md). Printers grouped by farm (the place they stand at, App\Models\Farm;
     * the ones not assigned yet are a group of their own), each on one row: status, the plate button, the order that
     * prints or the last one printed, the next one waiting. Everything else about a printer is on its detail (printer()).
     */
    public function dashboard(): View
    {
        $rows = $this->printerRows(FarmPrinter::with(['slots.color.material', 'agent', 'farm'])->orderBy('id')->get())->map(fn (array $row) => $row + $this->overview($row));

        return view('admin.farm.overview', [
            // farms in their `sort` order, the printers not assigned to a farm last (key 0)
            'groups' => $rows->groupBy(fn (array $row) => (int) $row['printer']->farm_id)
                ->sortBy(fn (Collection $g, int $id) => $id === 0 ? [1, 0, 0] : [0, (int) $g->first()['printer']->farm?->sort, $id]),
            'attention' => $this->attention()->with(['user', 'modelFile'])->latest('id')->limit(30)->get(),
            // pieces of trophy series that wait for the operator to refill a spool (TrophyFilament, docs/AX.md §21)
            'filament' => app(TrophyFilament::class)->waiting(),
        ]);
    }

    /** One printer with everything the overview used to show for every machine at once: camera, telemetry, commands, job, queue, spools, files. */
    public function printer(FarmPrinter $printer): View
    {
        $printer->load(['slots.color.material', 'agent', 'farm']);
        $row = $this->printerRows(collect([$printer]))->first();
        $files = app(PrinterFiles::class);

        return view('admin.farm.printer', [
            'printers' => collect([$row]),
            'printer' => $printer,
            'overview' => $this->overview($row),
            'colors' => FarmColor::with('material')->where('enabled', true)->get()->sortBy(fn ($c) => [$c->material->sort, $c->sort, $c->name])->values(),
            // the printer's disk (docs/AM.md §10): the agent's last list, the copies on the server, what must stay, what the commands said
            'files' => $printer->isAgentDriven() ? ['listing' => $files->listing($printer), 'fetched' => $files->fetched($printer), 'keep' => $files->keep($printer), 'commands' => $files->commands($printer)] : null,
        ]);
    }

    /**
     * What the short list says about a printer on top of its row: the status word (PrinterStatus), the order that
     * prints with the hour it should end, the last order printed, how many wait.
     *
     * @param  array{printer: FarmPrinter, job: FarmPrintJob|null, queue: Collection}  $row
     * @return array{status: array, running: FarmOrder|null, finish_at: Carbon|null, last: FarmOrder|null, waiting: Collection<int, FarmOrder>}
     */
    private function overview(array $row): array
    {
        $p = $row['printer'];
        // a manual printer has no job: the order the operator moved to "printing" is what runs on it
        $running = $row['job']?->order ?? FarmOrder::where('farm_printer_id', $p->id)->where('status', FarmOrder::STATUS_PRINTING)->where('giant', false)->latest('started_at')->first();
        $eta = $running ? $this->dispatcher->estimate($running->setRelation('printer', $p), $this->settings) : null;

        return [
            'status' => PrinterStatus::of($p, $row['job'], $running),
            'running' => $running,
            'finish_at' => $eta ? now()->addMinutes((int) $eta['finish_in']) : null,
            // what waits for this printer: its queue in its order, then the paid orders that wait for the admin's approval
            // (those hold the printer up by the admin, not by the queue; the row says which kind the first one is)
            'waiting' => $row['queue']->pluck('order')->concat(FarmOrder::where('farm_printer_id', $p->id)->where('status', FarmOrder::STATUS_PAID)->orderBy('paid_at')->orderBy('id')->get())->values(),
            'last' => $running ? null : FarmOrder::where('farm_printer_id', $p->id)->whereIn('status', [FarmOrder::STATUS_DONE, FarmOrder::STATUS_HANDED_OVER])
                ->whereNotNull('finished_at')->orderByDesc('finished_at')->first(),
            // prints that stopped on this printer and wait for the operator's word (docs/AL.md §25): they are not in the queue
            // and nothing starts them, so the row names them
            'stopped' => FarmOrder::where('farm_printer_id', $p->id)->where('status', FarmOrder::STATUS_STOPPED)->orderBy('id')->get(),
        ];
    }

    /** Printers, what runs on them, what waits, and when each waiting order will get its turn. */
    private function printerRows(Collection $printers): Collection
    {
        return $printers->map(function (FarmPrinter $p) {
            $queue = $this->dispatcher->queue($p)->load(['user', 'color', 'modelFile']);

            return [
                'printer' => $p,
                'job' => $p->activeJob()?->load('order.modelFile'),
                'queue' => $queue->map(fn (FarmOrder $o) => ['order' => $o, 'eta' => $this->dispatcher->estimate($o, $this->settings)]),
                // the last thing the agent was told to do with this machine today, and what came of it (a resume that was
                // confirmed by the printer's state, a start refused for an empty slot...)
                'command' => FarmCommand::where('farm_printer_id', $p->id)->where('created_at', '>', now()->subDay())->latest('id')->first(),
                // a cancel the printer has not confirmed or did not carry out: the order is cancelled, the machine is not free
                'cancel' => $p->isAgentDriven() ? $p->unconfirmedCancel() : null,
                // a pause or a resume the agent is still carrying out (a Kobra S1 resumes only after it has fed the filament,
                // which takes minutes): the card says so and offers no second one meanwhile
                'control' => $p->isAgentDriven() ? FarmCommand::controlInFlight($p) : null,
            ];
        });
    }

    /**
     * "Čeká na vás": orders waiting for the admin (to approve, to hand over, failed after payment, a print that stopped
     * and waits for "print again" or "cancel"), minus the ones the admin cleared from the list and nothing changed on since.
     */
    private function attention(): Builder
    {
        return FarmOrder::query()
            // (a part of a giant statue only when it stopped or failed: a printed one is the statue's business)
            ->where(fn ($q) => $q->where('status', FarmOrder::STATUS_PAID)->orWhere(fn ($d) => $d->where('status', FarmOrder::STATUS_DONE)->where('kind', '!=', FarmOrder::KIND_PIECE))->orWhere('status', FarmOrder::STATUS_STOPPED)
                ->orWhere(fn ($f) => $f->where('status', FarmOrder::STATUS_FAILED)->where(fn ($w) => $w->whereNotNull('paid_at')->orWhere('kind', FarmOrder::KIND_PIECE)))
                // the gateway refused to send money back to the card: somebody must do it by hand (CardRefunds)
                ->orWhereHas('refunds', fn ($r) => $r->where('status', PaymentRefund::STATUS_FAILED)
                    ->whereNotExists(fn ($d) => $d->from('payment_refunds as later')->whereColumn('later.farm_order_id', 'payment_refunds.farm_order_id')
                        ->where('later.status', PaymentRefund::STATUS_DONE)->whereColumn('later.id', '>', 'payment_refunds.id'))))
            ->where(fn ($q) => $q->whereNull('attention_cleared_at')->orWhereColumn('attention_cleared_at', '<', 'updated_at'));
    }

    /** The whole "Čeká na vás" list, or one order of it, cleared: the orders keep their state, nobody is mailed. */
    public function clearAttention(?FarmOrder $order = null): RedirectResponse
    {
        // toBase(): an Eloquent update would bump updated_at and the comparison above would be a race
        $n = ($order ? FarmOrder::whereKey($order->id) : $this->attention())->toBase()->update(['attention_cleared_at' => now()]);

        return redirect()->route('admin.farm.dashboard')->with('status', __('farm.admin.attention_cleared', ['n' => $n]));
    }

    public function index(Request $request): View
    {
        $status = (string) $request->query('status', '');

        return view('admin.farm.orders', [
            'orders' => FarmOrder::with(['user', 'modelFile', 'color', 'printer'])->where('kind', '!=', FarmOrder::KIND_PIECE)   // the parts of a statue are on its page
                ->when($status !== '', fn ($q) => $q->where('status', $status), fn ($q) => $q->whereNotNull('paid_at'))
                ->latest('id')->paginate(40)->withQueryString(),
            'status' => $status,
            'statuses' => array_keys(FarmOrder::TRANSITIONS),
        ]);
    }

    public function show(FarmOrder $order, ShippingCarrier $carrier): View
    {
        $order->load(['user', 'modelFile', 'color', 'printer', 'slot', 'material', 'events', 'printJobs', 'printerMaterial']);
        // parcels made before the code was stored (or the carrier did not know it yet): fetched while a drop-off still makes sense
        if ($order->packeta_packet_id && ! $order->packeta_consign_code && $order->shipped_at?->gt(now()->subDays(14))
            && ($code = $carrier->consignCode((string) $order->packeta_packet_id)) !== null) {
            $order->forceFill(['packeta_consign_code' => $code])->save();
        }

        return view('admin.farm.order', [
            'order' => $order,
            'targets' => array_values(array_filter(FarmOrder::TRANSITIONS[$order->status] ?? [], fn ($to) => $order->canMoveTo($to))),
            'eta' => $this->dispatcher->estimate($order, $this->settings),
            // a guest's order before its payment has no account and no credit (docs/AO.md)
            'balance' => $order->user ? app(Wallet::class)->balance($order->user) : null,
            // money back to the card: what can still go, and every refund with how it went
            'cardLeft' => app(CardRefunds::class)->refundable($order),
            'cardRefunds' => $order->refunds()->latest('id')->get(),
        ]);
    }

    public function gcode(FarmOrder $order): BinaryFileResponse
    {
        // the plate that prints next (the last one of several may be a smaller file), or the one asked for
        $plate = max(1, min((int) $order->plates, (int) request()->query('plate') ?: $order->nextPlate()));
        $path = $order->absoluteGcodePath($plate);
        abort_unless($path && is_file($path), 404);
        // the operator sends this file by hand: it must already select the customer's slot (by parts: the slot of this plate).
        // A tool changer (Prusa CORE One INDX) takes the file as sliced: GcodeSlot would not touch its tools but would rewrite
        // the temperatures of Prusa's start sequence (docs/AM.md §12d)
        $path = match (true) {
            (bool) $order->printer?->isToolChanger() => $path,
            $order->onePlate() => GcodeSlot::fileForMany($path, $order->filamentSlots(), PrintProfile::tempsForFilaments($order)),
            default => GcodeSlot::fileFor($path, $order->printer?->printsWithoutToolLine() ? null : (int) ($order->plateSpool($plate)?->slot ?? 0), PrintProfile::tempsForPlate($order, $plate), $order->isByParts() ? [] : $order->colorChanges()),
        };

        return response()->download($path, 'matplace-'.($order->number ?: $order->token).($order->plates > 1 ? '-p'.$plate : '').'.gcode', ['Content-Type' => 'text/x.gcode']);
    }

    public function snapshot(FarmOrder $order): BinaryFileResponse
    {
        $job = $order->latestJob();
        abort_unless($job && $job->snapshot_path && Storage::disk(config('farm.disk'))->exists($job->snapshot_path), 404);

        return response()->file(Storage::disk(config('farm.disk'))->path($job->snapshot_path), ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store']);
    }

    public function timelapse(FarmOrder $order): BinaryFileResponse
    {
        abort_unless($order->timelapse_path && Storage::disk(config('farm.disk'))->exists($order->timelapse_path), 404);

        return response()->file(Storage::disk(config('farm.disk'))->path($order->timelapse_path), ['Content-Type' => 'video/mp4']);
    }

    /**
     * "Nahrát fotku výtisku": the photo from the photo box or a phone goes to the farm disk as it is and the worker makes
     * it presentable (ComposePrintPhoto → PrintPhotos: the background off, a backdrop, every size) and rebuilds the
     * print's videos so they end with it.
     */
    public function printPhoto(Request $request, FarmOrder $order): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['photo' => ['required', 'file', 'max:30720', 'mimes:jpg,jpeg,png,webp,heic'], 'bg' => ['nullable', 'in:'.implode(',', PrintPhotos::backgrounds())], 'as_is' => ['nullable', 'boolean']]);
        $rel = $order->dir().'/photos/print-source.'.strtolower((string) $data['photo']->getClientOriginalExtension());
        $disk = Storage::disk(config('farm.disk'));
        $disk->makeDirectory(dirname($rel));
        $disk->putFileAs(dirname($rel), $data['photo'], basename($rel));
        ComposePrintPhoto::dispatch($order->id, $rel, $data['bg'] ?? null, $request->boolean('as_is'));
        // the video studio sends it in the background and waits for the photo (resources/js/site/video_studio.ts)
        if ($request->expectsJson()) {
            return response()->json(['ok' => true], 202);
        }

        return redirect()->to(route('admin.farm.orders.show', ['order' => $order, 'photo_wait' => 1]).'#foto')->with('status', 'Fotka se zpracovává (pozadí, podklad, velikosti); obnovte stránku za chvíli.');
    }

    /** The stored photo made again: as it is (the background kept), or with the background off. */
    public function printPhotoAgain(Request $request, FarmOrder $order): RedirectResponse|JsonResponse
    {
        $source = (string) ($order->photo_meta['source'] ?? '');
        if ($source === '' || ! Storage::disk(config('farm.disk'))->exists($source)) {
            $message = 'Původní fotka už na serveru není, vyfoťte kus znovu.';

            return $request->expectsJson() ? response()->json(['message' => $message], 422) : back()->with('error', $message);
        }
        $asIs = $request->boolean('as_is');
        ComposePrintPhoto::dispatch($order->id, $source, $order->photo_meta['bg'] ?? null, $asIs);

        return $request->expectsJson() ? response()->json(['ok' => true], 202)
            : back()->with('status', $asIs ? 'Fotka se připravuje bez odstranění pozadí; obnovte stránku za chvíli.' : 'Pozadí se odstraňuje; obnovte stránku za chvíli.');
    }

    /** The photo of the finished print goes (its renders and the uploaded file); the videos are built again without it. */
    public function printPhotoDelete(Request $request, FarmOrder $order, PrintPhotos $photos): RedirectResponse|JsonResponse
    {
        $source = (string) ($order->photo_meta['source'] ?? '');
        $photos->remove($order);
        // only the admin's own upload: a photo of the photo box stays in its list
        if (str_starts_with($source, $order->dir().'/photos/print-source.')) {
            Storage::disk(config('farm.disk'))->delete($source);
        }
        if ($order->timelapse_path) {
            AddFinishPhotoToVideo::dispatch($order->id);
        }

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('status', 'Fotka je smazaná, videa se přestaví bez ní.');
    }

    /** The admin's process overrides for one order (JSON object of slicer settings), then a new slice. */
    public function overrides(Request $request, FarmOrder $order, OrderService $orders): RedirectResponse
    {
        $data = $request->validate(['overrides' => ['nullable', 'string', 'max:4000']]);
        $raw = trim((string) ($data['overrides'] ?? ''));
        $decoded = $raw === '' ? [] : json_decode($raw, true);
        if (! is_array($decoded)) {
            return back()->with('error', 'Přepisy nejsou platný JSON objekt, například {"wall_loops": "3", "sparse_infill_pattern": "gyroid"}.');
        }
        $unknown = array_diff_key($decoded, PrintSettings::cleanOverrides($decoded));
        if ($unknown) {
            return back()->with('error', 'Tyhle klíče nejsou nastavení sliceru (jen malá písmena, číslice a podtržítka; hodnoty čísla nebo texty): '.implode(', ', array_keys($unknown)));
        }
        try {
            $orders->overrideByAdmin($order, $decoded);
        } catch (FarmRefusal $e) {
            return back()->with('error', 'Zakázka už stojí ve frontě nebo se tiskne; přepisy jdou měnit jen před zařazením.');
        }

        return back()->with('status', $decoded ? 'Přepisy uložené, zakázka se slicuje znovu.' : 'Přepisy zrušené, zakázka se slicuje znovu.');
    }

    public function approve(Request $request, FarmOrder $order): RedirectResponse
    {
        $this->flow->approve($order, $request->user()->id);

        return back()->with('status', __('farm.admin.saved'));
    }

    /** Manual status change. On a manual printer this is how "printing" and "done" happen at all. */
    public function status(Request $request, FarmOrder $order): RedirectResponse
    {
        $data = $request->validate(['to' => ['required', 'string', 'max:20'], 'note' => ['nullable', 'string', 'max:500'], 'tracking' => ['nullable', 'string', 'max:80']]);
        if (! $order->canMoveTo($data['to'])) {
            return back()->with('error', __('farm.admin.bad_transition'));
        }
        if ($data['to'] === FarmOrder::STATUS_FAILED) {
            $this->flow->fail($order, 'operator', 'admin', $request->user()->id, $data['note'] ?? null);
        } elseif ($data['to'] === FarmOrder::STATUS_STOPPED) {
            // stopped by hand (a manual printer, or a print the operator wants off the machine without deciding yet): the
            // order waits with its money held, a print still running gets a cancel
            $this->flow->stop($order, 'operator', 'admin', $request->user()->id, $data['note'] ?? null);
        } elseif ($data['to'] === FarmOrder::STATUS_QUEUED && $order->isStopped()) {
            $this->flow->reprint($order, $request->user()->id);
        } else {
            if ($data['to'] === FarmOrder::STATUS_PRINTING && ! $order->printJobs()->whereIn('status', FarmPrintJob::ACTIVE)->exists()) {
                // started by hand: keep a job row so the history and the calibration look the same as with an agent
                FarmPrintJob::create(['farm_order_id' => $order->id, 'farm_printer_id' => $order->farm_printer_id, 'slot' => (int) ($order->slot?->slot ?? 0), 'plate' => $order->nextPlate(), 'status' => FarmPrintJob::STATUS_PRINTING, 'started_at' => now()]);
                $order->printer?->update(['bed_clear' => false]);
            }
            if ($data['to'] === FarmOrder::STATUS_DONE) {
                $order->printJobs()->whereIn('status', FarmPrintJob::ACTIVE)->update(['status' => FarmPrintJob::STATUS_DONE, 'progress' => 100, 'finished_at' => now()]);
            }
            if (! empty($data['tracking'])) {
                $order->forceFill(['tracking' => $data['tracking']])->save();
            }
            if ($data['to'] === FarmOrder::STATUS_DONE && $order->status === FarmOrder::STATUS_PRINTING && $order->plates > 1) {
                // one plate of several came off: back to the queue for the next one, done only after the last
                $this->flow->plateFinished($order, 'admin', $request->user()->id);
            } else {
                $this->flow->move($order, $data['to'], 'admin', $request->user()->id, $data['note'] ?? null);
            }
        }

        return back()->with('status', __('farm.admin.saved'));
    }

    /**
     * "Vytisknout znovu": a print that stopped (on the printer's screen, by a cancel from its card, by the printer's
     * failure) goes back to the queue on the operator's word and only so (docs/AL.md §25). It starts at once when its
     * printer is free with the plate confirmed; the answer says which of the two happened.
     */
    public function reprint(Request $request, FarmOrder $order): RedirectResponse
    {
        if (! $order->isStopped()) {
            return back()->with('error', __('farm.admin.bad_transition'));
        }
        if (! $order->canMoveTo(FarmOrder::STATUS_QUEUED)) {
            return back()->with('error', __('farm.admin.stopped.no_files'));
        }
        $this->flow->reprint($order, $request->user()->id);
        $job = $order->refresh()->latestJob();
        $started = $job && $job->isActive();

        return back()->with('status', __($started ? 'farm.admin.stopped.reprint_started' : 'farm.admin.stopped.reprint_queued', ['number' => $order->number, 'printer' => (string) $order->printer?->name]));
    }

    /**
     * "Filament doplněn" (docs/AX.md §21): the pieces of this trophy series (the order itself or one of its pieces) that wait for a spool
     * are looked at again; those whose colours are all there now go on (sliced, or started when their machine is free). What still lacks
     * is said again.
     */
    public function filamentRefilled(FarmOrder $order, TrophyFilament $filament): RedirectResponse
    {
        $parent = $order->isSeriesPiece() ? $order->parent : $order;
        abort_unless($parent?->isSeries(), 404);
        $n = $filament->recheck($parent);
        $still = $parent->pieces()->get()->filter(fn (FarmOrder $p) => ! empty($p->series['wait']));
        if ($still->isNotEmpty()) {
            return back()->with('error', ($n > 0 ? 'Pokračuje kusů: '.$n.'. ' : '').'Stále chybí: '.TrophyFilament::text(TrophyFilament::merged($still)));
        }

        return back()->with('status', $n > 0 ? 'Filament je doplněný, kusy pokračují ('.$n.').' : 'Žádný kus na filament nečeká.');
    }

    /** A part of a giant statue sliced again, for another machine when one is chosen (GiantPrints::again). */
    public function pieceAgain(Request $request, FarmOrder $order, GiantPrints $giants): RedirectResponse
    {
        $data = $request->validate(['printer' => ['nullable', 'integer', 'exists:farm_printers,id']]);
        try {
            $giants->again($order, isset($data['printer']) ? FarmPrinter::find((int) $data['printer']) : null, $request->user()->id);
        } catch (\DomainException $e) {
            return back()->with('error', 'Díl teď nejde nařezat znovu: tiskne se, je hotový, nebo vybraná tiskárna nemá jeho barvu.');
        }

        return back()->with('status', 'Díl '.$order->number.' se řeže znovu.');
    }

    /** The parts of a giant statue shared out anew over the machines that hold its colour now (GiantPrints::replan). */
    public function replan(Request $request, FarmOrder $order, GiantPrints $giants): RedirectResponse
    {
        abort_unless($order->isGiant(), 404);
        $n = $giants->replan($order, $request->user()->id);

        return back()->with('status', $n ? "Rozděleno znovu, dílů k novému řezu: {$n}." : 'Rozdělení se nemění, žádný díl se neřeže znovu.');
    }

    /** Full spools of a colour on the shelf (1 kg each). */
    public function stock(Request $request, FarmColor $color): RedirectResponse
    {
        $data = $request->validate(['stock_spools' => ['required', 'integer', 'min:0', 'max:9999']]);
        $color->update(['stock_spools' => (int) $data['stock_spools']]);

        return back()->with('status', __('farm.admin.saved'));
    }

    /** Real time and weight after the print: the data the correction factors are calibrated from. */
    public function actuals(Request $request, FarmOrder $order): RedirectResponse
    {
        $data = $request->validate(['actual_minutes' => ['nullable', 'integer', 'min:1', 'max:100000'], 'actual_grams' => ['nullable', 'numeric', 'min:0.1', 'max:100000'],
            'quality_rating' => ['nullable', 'integer', 'min:1', 'max:5'], 'quality_note' => ['nullable', 'string', 'max:500']]);
        $this->flow->recordActuals($order, isset($data['actual_minutes']) ? (int) $data['actual_minutes'] : null, isset($data['actual_grams']) ? (float) $data['actual_grams'] : null, 'admin');
        if (array_key_exists('quality_rating', $data) || array_key_exists('quality_note', $data)) {
            $order->forceFill(['quality_rating' => $data['quality_rating'] ?? $order->quality_rating, 'quality_note' => $data['quality_note'] ?? $order->quality_note])->save();
        }

        return back()->with('status', __('farm.admin.saved'));
    }

    public function refund(Request $request, FarmOrder $order, Wallet $wallet): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:300']]);
        $amount = $wallet->giveBack($order, $request->user()->id, $data['note']);
        Affiliates::safely(fn () => app(Affiliates::class)->sync($order), 'commission refund');

        return back()->with('status', __('farm.admin.refunded', ['amount' => Money::of($amount, $order->currency)->format()]));
    }

    /**
     * "Vrátit na kartu": money of an order paid by card goes back to that card (CardRefunds::byAdmin), at most what the
     * card paid and has not got back; the gateway is asked right after (RefundToCard), the page says what came of it.
     */
    public function cardRefund(Request $request, FarmOrder $order, CardRefunds $refunds): RedirectResponse
    {
        $left = $refunds->refundable($order);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:'.max(0.01, $left)],
            'note' => ['required', 'string', 'max:300'],
        ]);
        $sent = $refunds->byAdmin($order, round((float) $data['amount'], 2), $data['note'], $request->user()->id);
        $failed = CardRefunds::failedFor($order->refresh());

        return $sent <= 0
            ? back()->with('error', __('farm.refund.admin.nothing'))
            : ($failed && $failed->created_at >= now()->subMinute()
                ? back()->with('error', __('farm.refund.admin.failed_now', ['error' => (string) $failed->error]))
                : back()->with('status', __('farm.refund.admin.sent', ['amount' => Money::of($sent, $order->currency)->format()])));
    }

    /** "Create the parcel": the finished print is announced to Packeta, handed over, and the customer gets the tracking link. */
    public function ship(Request $request, FarmOrder $order): RedirectResponse
    {
        try {
            $this->flow->ship($order, $request->user()->id);
        } catch (ShippingFailed $e) {
            // the carrier's own words; the order stays "done" so the operator can fix the address and try again
            return back()->with('error', __('farm.admin.ship_failed', ['reason' => $e->getMessage()]));
        } catch (\DomainException) {
            return back()->with('error', __('farm.admin.bad_transition'));
        }

        return back()->with('status', __('farm.admin.shipped', ['barcode' => $order->packeta_barcode]));
    }

    /** "New parcel": a second parcel of a handed-over order (lost, returned, a replacement); the first stays in the history. */
    public function reship(Request $request, FarmOrder $order): RedirectResponse
    {
        try {
            $this->flow->reship($order, $request->user()->id);
        } catch (ShippingFailed $e) {
            return back()->with('error', __('farm.admin.ship_failed', ['reason' => $e->getMessage()]));
        } catch (\DomainException) {
            return back()->with('error', __('farm.admin.bad_transition'));
        }

        return back()->with('status', __('farm.admin.reshipped', ['barcode' => $order->packeta_barcode]));
    }

    /** "Sent": the finished print was posted as an ordinary letter (no carrier, no number); the customer is told. */
    public function shipLetter(Request $request, FarmOrder $order): RedirectResponse
    {
        try {
            $this->flow->shipLetter($order, $request->user()->id);
        } catch (\DomainException) {
            return back()->with('error', __('farm.admin.bad_transition'));
        }

        return back()->with('status', __('farm.admin.letter.done'));
    }

    /** The print does not go into a letter: it leaves as a parcel to the same address, for what the customer paid. */
    public function letterToParcel(Request $request, FarmOrder $order): RedirectResponse
    {
        try {
            $this->flow->letterToParcel($order, $request->user()->id);
        } catch (\DomainException) {
            return back()->with('error', __('farm.admin.bad_transition'));
        }

        return back()->with('status', __('farm.admin.letter.now_parcel'));
    }

    /** The label of a letter (105 × 74 mm, an A7 on its side): who it goes to, small who sends it and the order's number. */
    public function letterLabel(FarmOrder $order): Response
    {
        abort_unless($order->isLetter() && $order->paid_at, 404);
        $pdf = Pdf::loadView('admin.farm.letter_label', ['order' => $order, 'to' => (array) $order->shipping_address,
            'from' => (string) app(FarmSettings::class)->get('letter_return')])->setPaper([0, 0, 105 / 25.4 * 72, 74 / 25.4 * 72]);

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="matplace-'.$order->number.'-letter.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    /** The label to stick on the box; ?pos=1–4 lays it into that quarter of an A4 sheet of peel-off labels. */
    public function label(Request $request, FarmOrder $order, ShippingCarrier $carrier): Response|RedirectResponse
    {
        abort_unless($order->packeta_packet_id, 404);
        $quarter = $request->query('pos') !== null ? (int) $request->query('pos') : null;
        abort_unless($quarter === null || ($quarter >= 1 && $quarter <= 4), 404);
        try {
            $pdf = $carrier->labelPdf((string) $order->packeta_packet_id, Parcel::forOrder($order)->external, $quarter);
        } catch (ShippingFailed $e) {
            return back()->with('error', __('farm.admin.ship_failed', ['reason' => $e->getMessage()]));
        }

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="matplace-'.$order->number.'-label.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    /** "The plate is empty" — the one confirmation without which nothing starts by itself. */
    public function bed(Request $request, FarmPrinter $printer): RedirectResponse|JsonResponse
    {
        $clear = $request->boolean('clear');
        // a running print sits on the plate: "clear" would let the next job start onto it
        if ($clear && $printer->isPrintingNow()) {
            return $this->answer($request, false, __('farm.admin.bed_locked'));
        }
        $printer->update(['bed_clear' => $clear, 'bed_cleared_at' => $clear ? now() : $printer->bed_cleared_at]);
        $started = $clear ? $this->dispatcher->kick($printer) : null;

        return $this->answer($request, true, $started ? __('farm.admin.started', ['number' => $started->order->number]) : __('farm.admin.saved'));
    }

    /** Pause / resume / cancel of the running print (and the chamber light, the spool dryer), carried out by the agent. */
    public function command(Request $request, FarmPrinter $printer): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:pause,resume,cancel,light_on,light_off,dry_on,dry_off,reset'],
            'dry_temp' => ['nullable', 'integer', 'min:35', 'max:70'],
            'dry_hours' => ['nullable', 'integer', 'min:1', 'max:24'],
        ]);
        if (! $printer->isAgentDriven()) {
            return $this->answer($request, false, __('farm.admin.no_job'));
        }
        if (str_starts_with($data['type'], 'light_')) {
            FarmCommand::create(['farm_printer_id' => $printer->id, 'type' => FarmCommand::TYPE_LIGHT, 'payload' => ['on' => $data['type'] === 'light_on'], 'created_by' => $request->user()->id]);

            return $this->answer($request, true, __('farm.admin.command_sent'));
        }
        if (str_starts_with($data['type'], 'dry_')) {
            // the ACE dries every spool in the box at once; PLA 45–50 °C, PETG 55 °C (the ACE Pro stops at 55)
            $payload = ['on' => $data['type'] === 'dry_on', 'temp' => (int) ($data['dry_temp'] ?? 50), 'minutes' => 60 * (int) ($data['dry_hours'] ?? 4)];
            FarmCommand::create(['farm_printer_id' => $printer->id, 'type' => FarmCommand::TYPE_DRY, 'payload' => $payload, 'created_by' => $request->user()->id]);

            return $this->answer($request, true, __('farm.admin.command_sent'));
        }
        if ($data['type'] === 'reset') {
            // a failed print leaves Klipper in "error" until somebody clears it, and the queue waits meanwhile; this
            // does from the desk what the operator did on the printer's screen (U #2, 12 Oct 2026)
            FarmCommand::create(['farm_printer_id' => $printer->id, 'type' => FarmCommand::TYPE_RESET, 'created_by' => $request->user()->id]);

            return $this->answer($request, true, __('farm.admin.command_sent'));
        }
        $job = $printer->activeJob();
        if (! $job && $data['type'] === 'cancel') {
            // the order is cancelled already, the printer has not let go of its print: the cancel may be sent again
            $job = $printer->unconfirmedCancel()?->printJob;
        }
        if (! $job) {
            return $this->answer($request, false, __('farm.admin.no_job'));
        }
        // one pause or resume at a time: the agent carries them out one after another, and a Kobra S1 confirms a resume only
        // after minutes (F26-000162: three presses, two of them ended as failures while the first was still at work).
        // A cancel always goes through.
        if ($data['type'] !== 'cancel' && ($running = FarmCommand::controlInFlight($printer))) {
            return $this->answer($request, false, __('farm.admin.control.busy_'.$running->type));
        }
        FarmCommand::create(['farm_printer_id' => $printer->id, 'farm_print_job_id' => $job->id, 'type' => $data['type'], 'created_by' => $request->user()->id]);

        return $this->answer($request, true, __('farm.admin.command_sent'));
    }

    /** The dashboard buttons post over fetch and show the answer as a short toast; without JavaScript it is the redirect + flash. */
    private function answer(Request $request, bool $ok, string $message): RedirectResponse|JsonResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['ok' => $ok, 'message' => $message], $ok ? 200 : 422);
        }

        return back()->with($ok ? 'status' : 'error', $message);
    }

    public function printerSnapshot(FarmPrinter $printer): BinaryFileResponse
    {
        abort_unless($printer->snapshot_path && Storage::disk(config('farm.disk'))->exists($printer->snapshot_path), 404);

        return response()->file(Storage::disk(config('farm.disk'))->path($printer->snapshot_path), ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store']);
    }
}
