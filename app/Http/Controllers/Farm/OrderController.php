<?php

namespace App\Http\Controllers\Farm;

use App\Domain\Affiliate\Coupons;
use App\Domain\Calculation\BigModel as Threshold;
use App\Domain\Farm\BigModel;
use App\Domain\Farm\CardRefunds;
use App\Domain\Farm\ColorLimit;
use App\Domain\Farm\Dispatcher;
use App\Domain\Farm\FarmGate;
use App\Domain\Farm\FarmRefusal;
use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\FarmState;
use App\Domain\Farm\FigureMinSize;
use App\Domain\Farm\GiantMap;
use App\Domain\Farm\GiantPlan;
use App\Domain\Farm\GiantPrints;
use App\Domain\Farm\InsufficientCredit;
use App\Domain\Farm\ModelValidator;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\OrderService;
use App\Domain\Farm\Palette;
use App\Domain\Farm\PlateLayout;
use App\Domain\Farm\PrintSettings;
use App\Domain\Farm\Shipping;
use App\Domain\Farm\StatuePrice;
use App\Domain\Farm\TrophySeriesPrice;
use App\Domain\Farm\TrophySeriesPrints;
use App\Domain\Farm\Wallet;
use App\Domain\Files\PaintedColors;
use App\Domain\Social\SocialPublisher;
use App\Domain\Tools\ArtGenerator;
use App\Domain\Tools\GiantInquiries;
use App\Domain\Tools\GiantStatue;
use App\Domain\Tools\MapColours;
use App\Domain\Tools\MapTileOrders;
use App\Domain\Tools\MapVillage;
use App\Domain\Tools\TrophyColors;
use App\Domain\YouTube\FarmVideos;
use App\Engines\Contracts\PaymentGateway;
use App\Engines\Mesh\PreviewMesh;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Controller;
use App\Models\AnonymousSession;
use App\Models\Calculation;
use App\Models\CatalogModel;
use App\Models\DesignerModel;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterSlot;
use App\Models\Intake;
use App\Models\ModelFile;
use App\Models\Payment;
use App\Models\User;
use App\Support\Bots;
use App\Support\Countries;
use App\Support\Currency;
use App\Support\MeshResponse;
use App\Support\Money;
use App\Support\Track;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * "Print on our printer" (the customer rents it): the customer's side of a farm order. An account, or a guest: a guest's
 * order belongs to the anonymous session that made it and is paid by card with an e-mail, which gives it an account
 * (App\Domain\Farm\GuestCheckout, docs/AO.md). An order is visible to its owner, its session, the signed link of the
 * guest's mail, and admins.
 */
class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders, private readonly FarmSettings $settings, private readonly Wallet $wallet, private readonly Shipping $shipping) {}

    /** What rides from the start page to the order (a repeated print, a refused order), under the names the store takes. */
    /** session key: an admin looks at the order's page as a customer does */
    private const CUSTOMER_VIEW = 'farm.customer_view';

    private const CARRIED = ['quality' => 'quality', 'strength' => 'strength', 'supports' => 'supports', 'copies' => 'copies', 'scale' => 'scale',
        'color' => 'color', 'second' => 'second_color', 'second_color' => 'second_color', 'change' => 'change_color', 'change_color' => 'change_color',
        'by_parts' => 'by_parts', 'part' => 'part_color', 'part_color' => 'part_color', 'colors' => 'colors'];

    /**
     * The entrance for whatever does not come from the calculator with a signed-in customer: an own upload, a
     * designer's card, an inspiration page, "print again", a guest back from the login, a refused order. No colours
     * and no settings here: both are chosen once, on the order page. What the address hands over (the calculation,
     * the settings and colours of a repeated print) rides along to the order in hidden fields.
     */
    public function start(Request $request): View|RedirectResponse
    {
        if ($guest = $this->guestBlocked($request)) {
            return $guest;
        }
        $file = $request->query('file') ? ModelFile::where('uuid', $request->query('file'))->first() : null;
        // a designer's model from the catalogue: the file is the card's, the customer never holds it
        $card = $request->query('designer_model') ? DesignerModel::with(['profile', 'modelFile', 'images'])->find((int) $request->query('designer_model')) : null;
        $card = $card?->isPrintable() ? $card : null;
        if ($card) {
            $file = $card->modelFile;
        }
        // the customer's own file of a model seen in the inspiration catalogue (any licence: they rent the printer and print for themselves)
        $inspiration = $request->query('source') ? CatalogModel::shown()->find((int) $request->query('source')) : null;
        // a refused order (too big, daily limit…) comes back with what the customer had sent
        $old = (array) $request->session()->getOldInput();
        $calcToken = (string) ($old['calc'] ?? $request->query('calc', ''));
        // from the calculator (a guest who had to sign in first): the calculation knows the model and the settings
        $calc = ! $file && $calcToken !== '' ? Calculation::with('modelFile')->where('token', $calcToken)->first() : null;
        $file ??= $calc?->modelFile;
        if ($old && ! $card) {
            $file ??= isset($old['file']) ? ModelFile::where('uuid', (string) $old['file'])->first() : null;
        }
        $carry = [];
        foreach (self::CARRIED as $from => $to) {
            $value = $old ? ($old[$from] ?? null) : $request->query($from);
            if ($value !== null && $value !== '' && $value !== []) {
                $carry[$to] = $value;
            }
        }
        // the customer starts an order here (the calculator's signed-in way goes straight to store: order_created).
        // Never a robot, and once per browser session and thing in half an hour: this page is a plain link on every model
        // of the catalogue (/farm?source=…), and a crawler following it wrote 942 and 962 "orders started" on 9 and
        // 10 Nov 2026 (docs/AP.md §14); a reload or the way back from the login is the same start, not another one.
        $startKey = 'order_started.'.sha1(($card ? 'card:'.$card->id : ($file ? 'file:'.$file->id : ($inspiration ? 'source:'.$inspiration->id : 'empty'))));
        if (! Bots::is($request) && (! $request->hasSession() || (int) $request->session()->get($startKey, 0) < now()->subMinutes(30)->timestamp)) {
            if ($request->hasSession()) {
                $request->session()->put($startKey, now()->timestamp);
            }
            Track::event('order_started', $card ?? $file, array_filter(['tool' => $file?->origin === 'tool' ? $file->kind() : null, 'kind' => $card ? 'card' : ($inspiration ? 'inspiration' : ($calc ? 'calculation' : 'file'))]));
        }

        return view('farm.start', [
            'file' => $file,
            'card' => $card,
            'inspiration' => $inspiration,
            'calc' => $calc,
            'carry' => $carry,
            // no 3D preview of a designer's file that is not offered for download
            'previewUrl' => $file && (! $card || $card->download_allowed || $request->user()?->isAdmin() || ($request->user() && $request->user()->id === $card->profile->user_id)) ? route('api.files.view', $file) : null,
            'bed' => $this->orders->largestBed(),
            'settings' => $this->settings->all(),
            // a guest has no credit (null: the page offers the login instead)
            'balance' => $request->user() ? $this->wallet->balance($request->user()) : null,
            // null = no daily count (the admin, or the limit switched off in the settings); a guest counts by the session
            'slicesLeft' => $this->settings->get('daily_slices_per_user') > 0 && ! $request->user()?->isAdmin() && ($who = $request->user() ?? $this->session($request))
                ? max(0, (int) $this->settings->get('daily_slices_per_user') - $this->orders->slicesToday($who)) : null,
        ]);
    }

    /**
     * What a calculation hands over to its order: the quality, how many pieces, the size, the kind of plastic (PLA,
     * PETG… the order starts on it when it is loaded), "no supports", and the infill as the nearest strength preset.
     *
     * @return array{quality: ?string, strength: ?string, supports: ?string, copies: int, scale: float, material: ?string}
     */
    private function fromCalculation(Calculation $calc): array
    {
        $p = (array) $calc->params;
        $strength = null;
        if (isset($p['infill']) && ($presets = collect($this->settings->get('strengths'))->map(fn ($s) => abs((int) $s['infill'] - (int) $p['infill']))->sort())->isNotEmpty()) {
            $strength = (string) $presets->keys()->first();
        }

        return [
            'quality' => isset($p['quality']) ? (string) $p['quality'] : null,
            'strength' => $strength,
            // "no supports" stays "no"; the farm has no forced "yes", that one is left to the slicer
            'supports' => ($p['supports'] ?? null) === false ? 'off' : null,
            'copies' => max(1, min(PlateLayout::MAX_COPIES, (int) ($p['quantity'] ?? 1))),
            'scale' => max(0.25, min((float) config('pricing.max_scale', 4), (float) ($p['scale'] ?? 1))),
            'material' => isset($p['material']) ? (string) $p['material'] : null,
        ];
    }

    /**
     * The colours a new order starts with, so that it is sliced and priced for the right machine at once; the
     * customer changes them on the order page. What was asked for (a repeated print, a refused order) wins while it
     * is still loaded; else a design that names its colours (a picture in filament colours, a QR code, a box and its
     * lid in two colours) gets the spools of one machine nearest to them, a design in one freely chosen colour (a blue
     * box) the spool nearest to it, and anything else the first colour of the calculation's kind.
     *
     * The colours picked for the customer come from one machine and stay within its number of spool positions (ColorLimit,
     * docs/AL.md §19); `cap` asks the same of colours a print made again brings along (a spool gone meanwhile is dropped).
     *
     * @param  array{color?: int|null, changes?: list<int|null>|null, by_parts?: bool|null, parts?: array<string, int|null>|null, cap?: bool}  $wish
     * @return array{color: ?int, changes: list<int>, by_parts: bool, parts: array<string, int>}
     */
    public function preselect(ModelFile $file, string $quality, ?string $material, array $wish): array
    {
        // a plate with a code or a text prints in two colours: the second one has to sit in the same machine (its ACE
        // changes the spool), so every colour lists the other spools of its machine that go with it
        $changes = $file->colorChanges();
        $twoColor = $file->colorChangeMm() ?? ($changes[0]['z'] ?? null);
        // the separately printed parts of the design (a box and its lid, the plates of a layered picture): each may
        // take its own spool of the machine, printed one after another
        $parts = OrderService::designParts($file);
        // a map in its colours: its colours picked from the spools of a tool changer alone (MapColours)
        $toolOnly = $file->toolChangerOnly();
        $colors = $this->orders->offeredColors($quality)->map(function ($r) use ($twoColor, $parts, $quality, $toolOnly) {
            // every machine that holds this colour (its own first) with its other spools and how many colours it takes: the
            // spools picked for the customer come from one machine (nearestSet); the second colours of all of them filter a wish
            $machines = $twoColor || $parts ? $this->orders->firstsAcross($r['slot'], null, $quality)->filter(fn ($f) => ! $toolOnly || $f->printer->isToolChanger())->map(fn ($f) => ['main' => $f->id, 'limit' => $f->printer->colorLimit(),
                'spools' => $this->orders->secondSpools($f)->map(fn ($s) => ['id' => $s->color->id, 'hex' => $s->color->hex])->values()->all()])->values()->all() : [];
            $seconds = [];
            foreach ($machines as $m) {
                foreach ($m['spools'] as $s) {
                    $seconds[$s['id']] ??= $s;
                }
            }

            return [
                'id' => $r['color']->id, 'name' => $r['color']->displayName(), 'code' => $r['color']->material->code, 'hex' => $r['color']->hex,
                'enough' => $r['slot']->availableGrams() > 50,
                'seconds' => array_values($seconds), 'machines' => $machines,
            ];
        })->sortBy(fn ($c) => [$c['code'] === $material ? 0 : 1, $c['name']])->values()->all();
        $wantedColor = (int) ($wish['color'] ?? 0);
        $wantedChanges = array_values(array_map('intval', (array) ($wish['changes'] ?? [])));
        $partWanted = array_map('intval', (array) ($wish['parts'] ?? []));
        $capTo = null;   // how many colours the machine the picks come from takes (nearestSet, fitToOneMachine)
        $said = $wantedColor || $wantedChanges || $partWanted || ($wish['by_parts'] ?? null) !== null;
        // the colour asked for when it is still loaded; else none yet (below: a design that names its colours): the
        // order starts on the cheapest kind loaded, or the calculation's, and the order page offers that machine's colours first
        $preselect = collect($colors)->firstWhere('id', $wantedColor)['id'] ?? null;
        $bodyHex = ($file->tool_params['part_colors']['body']['hex'] ?? null) ?: ($file->codeColors()[0] ?? null);
        // only a design that names its colours (a picture in filament colours, a QR code) has them ticked in advance;
        // a plate with a raised text is fine in one colour and starts that way, as it always did. A QR code reads only
        // in two colours: the pair of spools nearest to the design is ticked (a light plate, a dark code)
        $named = ! empty($file->tool_params['color_changes']) || $file->codeColors() !== null;
        if ($named && $changes && ! $wantedColor && ! $wantedChanges && ($near = self::nearestSet($colors, $bodyHex, array_column($changes, 'hex')))) {
            [$preselect, $wantedChanges] = $near;
        }
        // a change is ticked only when the machine of the first colour really holds the spool (or it is that very colour)
        $machine = collect(collect($colors)->firstWhere('id', $preselect)['seconds'] ?? [])->pluck('id')->push($preselect);
        $changePick = array_map(fn ($i) => ($want = (int) ($wantedChanges[$i] ?? 0)) && $machine->contains($want) ? $want : 0, array_keys($changes));
        // by parts: ticked on from the start when the design names different colours for its parts or is a picture of stacked plates
        $partHex = self::partHexes($file, $parts);
        // … or must print its colours together on one plate (a medal with its motif flush): by parts from the start, so the order reaches the one-plate slice
        $byParts = ($wish['by_parts'] ?? null) !== null ? (bool) $wish['by_parts'] : (count($parts) >= 2 && ($file->kind() === ArtGenerator::KIND || $file->onePlateRequired() || count(array_unique(array_filter($partHex))) >= 2));
        // a design in one colour chosen freely on its page (a blue box): the spool nearest to that colour; designs that
        // name several colours (changes, parts, a QR code) pick theirs above and below
        $oneHex = ! $named && ! $byParts && ! $changes ? ((string) ($bodyHex ?: (collect((array) ($file->tool_params['part_colors'] ?? []))->first()['hex'] ?? '')) ?: null) : null;
        if ($oneHex && ! $said && ($offeredNow = array_filter($colors, fn ($c) => $c['enough']))) {
            $preselect = collect($offeredNow)->sortBy(fn ($c) => self::hexDistance((string) $c['hex'], $oneHex))->first()['id'] ?? $preselect;
            $machine = collect(collect($colors)->firstWhere('id', $preselect)['seconds'] ?? [])->pluck('id')->push($preselect);
        }
        // a bust, a figure or a pet made from a photo starts in bronze, the way its preview shows it (Roman, 15 Nov 2026:
        // the order opened in orange): the spool named in farm.figure_color when it is loaded with enough on it, else
        // the loaded one nearest to that bronze. A colour the customer asked for stays theirs
        if ($preselect === null && ! $said && $file->origin === 'generated' && ($offeredNow = array_filter($colors, fn ($c) => $c['enough']))) {
            $wanted = Str::lower(Str::ascii((string) config('farm.figure_color.name', 'marrakes')));
            $preselect = collect($offeredNow)->first(fn ($c) => $wanted !== '' && str_contains(Str::lower(Str::ascii((string) $c['name'])), $wanted))['id']
                ?? collect($offeredNow)->sortBy(fn ($c) => self::hexDistance((string) $c['hex'], (string) config('farm.figure_color.hex', '#a9713f')))->first()['id'] ?? null;
            $machine = collect(collect($colors)->firstWhere('id', $preselect)['seconds'] ?? [])->pluck('id')->push($preselect);
        }
        // the first colour already chosen (by parts just switched on, Baku F26 order 509, 24 Nov 2026: both parts stayed gold
        // and the preview showed one colour) keeps its spool; only the machines holding it are searched for the other parts
        $pool = $wantedColor && $preselect !== null ? array_values(array_filter($colors, fn ($c) => $c['id'] === $preselect)) : $colors;
        // a map in its colours: the colours a tool changer holds (their `machines` are tool changers alone), when any does
        if ($toolOnly && ($onTools = array_values(array_filter($pool, fn ($c) => $c['machines'] !== [])))) {
            $pool = $onTools;
        }
        // parts named by the caller, even none of them ("every part the main colour"), are not picked again
        if ($byParts && ! $partWanted && ($wish['parts'] ?? null) === null && count(array_filter($partHex)) >= 1 && ($near = self::nearestSet($pool, $partHex[$parts[0]] ?? null, array_values(array_map(fn ($h) => (string) ($h ?: ''), array_slice($partHex, 1)))))) {
            // no part chosen yet: the first colour follows the first part (the box), the other parts take the spool of that
            // machine nearest to their own colour (the first colour itself counts: "the main colour")
            [$preselect, $picks, $capTo] = $near;
            $machine = collect(collect($colors)->firstWhere('id', $preselect)['seconds'] ?? [])->pluck('id')->push($preselect);
            foreach (array_slice($parts, 1) as $i => $part) {
                $partWanted[$part] = $partHex[$part] ? (int) ($picks[$i] ?? 0) : 0;
            }
        }
        // a map in its colours: roads, paved ground and paths never on one spool (MapColours::separate; order 666 had paved and paths both white)
        if ($toolOnly && $byParts && $preselect !== null && $partWanted && ($entry = collect($colors)->firstWhere('id', $preselect))) {
            $spools = [(int) $preselect => (string) $entry['hex']];
            foreach ((array) ($entry['machines'][0]['spools'] ?? $entry['seconds'] ?? []) as $s) {
                $spools[(int) $s['id']] ??= (string) $s['hex'];
            }
            [$partWanted] = MapColours::separate($partHex, $partWanted, $spools, (int) $preselect);
        }
        $partPick = [];
        // the spools picked for the customer stay within what one print takes on one machine: the machine nearestSet chose,
        // or (a print made again, `cap`) the machine holding most of the colours asked for – a design of more colours than
        // that machine has positions opens with the rest on the first colour and says so (colors_over). A colour the
        // customer named himself is refused by OrderService instead (too_many_colors with the machine's number)
        $ours = ($partWanted && empty($wish['parts'])) || ! empty($wish['cap']);
        if ($ours && $partWanted && $capTo === null) {
            [$partWanted, $capTo] = self::fitToOneMachine(collect($colors)->firstWhere('id', $preselect)['machines'] ?? [], (int) $preselect, $partWanted);
        }
        $cap = $capTo ?? ColorLimit::farm();
        $used = [(int) $preselect];
        foreach ($parts as $part) {
            $want = (int) ($partWanted[$part] ?? 0);
            $partPick[$part] = $want && $machine->contains($want) && $want !== $preselect ? $want : 0;
            if ($ours && $partPick[$part] && ! in_array($partPick[$part], $used, true)) {
                if (count($used) >= $cap) {
                    $partPick[$part] = 0;
                } else {
                    $used[] = $partPick[$part];
                }
            }
        }

        return ['color' => $preselect, 'changes' => $changePick, 'by_parts' => $byParts && count($parts) >= 2, 'parts' => $partPick];
    }

    /**
     * The colours asked for narrowed to one machine holding the first colour: the one that holds most of them, then the
     * one with more positions. A part whose colour that machine lacks gets the first colour. Returns the narrowed wish
     * and the machine's colour limit (null when no machine is known).
     *
     * @param  list<array{main: int, limit: int, spools: list<array{id: int, hex: string}>}>  $machines
     * @param  array<string, int>  $wanted  part → colour
     * @return array{0: array<string, int>, 1: ?int}
     */
    private static function fitToOneMachine(array $machines, int $first, array $wanted): array
    {
        $asked = array_unique(array_filter(array_map('intval', $wanted), fn ($id) => $id > 0 && $id !== $first));
        $best = null;
        foreach ($machines as $m) {
            $held = array_map('intval', array_column($m['spools'], 'id'));
            $n = count(array_intersect($asked, $held));
            if ($best === null || $n > $best[0] || ($n === $best[0] && (int) $m['limit'] > $best[1])) {
                $best = [$n, (int) $m['limit'], $held];
            }
        }
        if ($best === null) {
            return [$wanted, null];
        }

        return [array_map(fn ($id) => in_array((int) $id, $best[2], true) || (int) $id === $first ? (int) $id : 0, $wanted), $best[1]];
    }

    /**
     * The colour a design names for each of its parts, null when it names none.
     *
     * @param  list<string>  $parts
     * @return array<string, ?string>
     */
    private static function partHexes(ModelFile $file, array $parts): array
    {
        return array_map(fn ($part) => (($file->tool_params['part_colors'][$part]['hex'] ?? null) ?: PaintedColors::partHex($file, $part)) ?: null, array_combine($parts, $parts) ?: []);
    }

    /**
     * A tool's design printed by parts that names more colours than one print takes: what the order page says at once,
     * with the way back to the colours in the tool (docs/AL.md §14.10). Null otherwise.
     *
     * @return array{text: string, link: string, url: ?string}|null
     */
    private function colorsOver(FarmOrder $order): ?array
    {
        $file = $order->modelFile;
        if ($file?->toolChangerOnly() && $order->isByParts()) {
            return $this->ownSpoolsNote($order);
        }
        if (! $file || $file->origin !== 'tool' || ! $order->isByParts()) {
            return null;
        }
        $hexes = array_map('strtolower', array_filter(self::partHexes($file, array_column($order->partPlates(), 'part'))));
        // as many colours as the roomiest machine holding the first colour takes (the page offers those machines' cards)
        $slot = $order->slot()->first();
        $limit = ($slot ? $this->orders->firstsAcross($slot, $order)->max(fn (FarmPrinterSlot $f) => $f->printer->colorLimit()) : null) ?: ($order->printer?->colorLimit() ?? ColorLimit::farm());
        if (count(array_unique($hexes)) <= $limit) {
            return null;
        }

        return ['text' => __('farm.refuse.too_many_colors', ['n' => $limit]), 'link' => __('farm.order.colors_fix'), 'url' => UploadController::toolOf($file)['url'] ?? null];
    }

    /**
     * A map in its colours whose roads, paved ground or paths do not have their nearest spool because another of them has it
     * (MapColours::separate): the order page says which part took the next nearest colour. Null when none did.
     *
     * @return array{text: string, link: string, url: ?string}|null
     */
    private function ownSpoolsNote(FarmOrder $order): ?array
    {
        $file = $order->modelFile;
        $main = $order->slot()->with('color')->first();
        if (! $file || ! $main?->color) {
            return null;
        }
        $spools = collect([$main])->concat($this->orders->secondSpools($main))->mapWithKeys(fn (FarmPrinterSlot $s) => [(int) $s->farm_color_id => (string) $s->color?->hex])->all();
        $colorOf = [];
        $hexOf = [];
        foreach ($order->partPlates() as $p) {
            $part = (string) $p['part'];
            $colorOf[$part] = (int) ($p['color_id'] ?? 0) ?: (int) $main->farm_color_id;
            $hexOf[$part] = PaintedColors::partHex($file, $part);
        }
        $moved = [];
        foreach ($hexOf as $part => $hex) {
            if (MapColours::ownPart($hex) === null || ! $spools) {
                continue;
            }
            $ids = array_keys($spools);
            usort($ids, fn (int $a, int $b) => Palette::distance($spools[$a], (string) $hex) <=> Palette::distance($spools[$b], (string) $hex));
            $nearest = (int) $ids[0];
            $holder = collect($hexOf)->keys()->first(fn ($q) => $q !== $part && MapColours::ownPart($hexOf[$q]) !== null && $colorOf[$q] === $nearest);
            if ($colorOf[$part] !== $nearest && $holder !== null) {
                $moved[] = OrderService::partLabel($file, $part);
            }
        }

        return $moved ? ['text' => __('map.own.separate', ['parts' => implode(', ', $moved)]), 'link' => '', 'url' => null] : null;
    }

    /** How far two colours are apart, the way the calculation measures it too (Palette::distance, CIE76 in Lab). */
    private static function hexDistance(string $a, string $b): float
    {
        return Palette::distance($a, $b);
    }

    /**
     * The first colour (its machine) and a spool of that machine for every change, together nearest to the colours the
     * design was made in. A spool may serve several changes; the first colour itself may be one of them (A, B, A).
     *
     * Machine by machine (every colour lists the machines holding it, `machines`): the picks are always one machine's
     * spools, so the order starts on it and its number of positions is what the picks are capped to (docs/AL.md §19).
     *
     * @param  list<array<string, mixed>>  $colors  the colours on offer (preselect), every colour with its `machines` (else `seconds`)
     * @param  list<string>  $wanted  hex of every change, bottom to top
     * @return array{0: int, 1: list<int>, 2: int}|null the first colour, a colour per change and the machine's colour limit; null when nothing is loaded
     */
    private static function nearestSet(array $colors, ?string $bodyHex, array $wanted): ?array
    {
        $far = fn (?string $a, string $b) => Palette::distance($a, $b);
        $best = null;
        foreach ($colors as $c) {
            if (! $c['enough']) {
                continue;
            }
            foreach ($c['machines'] ?: [['main' => null, 'limit' => ColorLimit::farm(), 'spools' => $c['seconds']]] as $m) {
                $spools = array_merge([['id' => $c['id'], 'hex' => $c['hex']]], $m['spools']);
                $d = $bodyHex ? $far($c['hex'], $bodyHex) : 0.0;
                $picks = [];
                foreach ($wanted as $hex) {
                    $near = null;
                    foreach ($spools as $s) {
                        $e = $far($s['hex'], $hex);
                        if ($near === null || $e < $near[0]) {
                            $near = [$e, (int) $s['id']];
                        }
                    }
                    $d += $near[0];
                    $picks[] = $near[1];
                }
                // a design in several colours wants several spools: a machine with one spool scores worse than one with many
                $d += max(0, count(array_unique(array_merge([$c['id']], array_column($wanted ? $spools : [], 'id')))) < min(count($wanted) + 1, (int) $m['limit']) ? 200 : 0);
                if ($best === null || $d < $best[0]) {
                    $best = [$d, (int) $c['id'], $picks, (int) $m['limit']];
                }
            }
        }

        return $best ? [$best[1], $best[2], $best[3]] : null;
    }

    /** "Print again": the start page with this order's model, settings and colours; a colour no longer loaded is replaced on the order page. */
    /**
     * The old address of "print again" (a link that went to the start page with the settings): a GET makes nothing,
     * it opens the order, whose button makes the new one (again).
     */
    public function repeat(Request $request, FarmOrder $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);

        return redirect()->route('farm.orders.show', $order);
    }

    /**
     * "Print again" (docs/AL.md §15): a new order of the same file and settings straight away, on its page with the
     * colours to choose – the old ones ticked while they are loaded. Copies, quality, strength, supports, size and
     * unit, the advanced numbers, the parts and their colours (a painted 3MF's too), the second colour and the
     * changes, the note; not the delivery (the customer picks it again, the prices may have moved). A double click or
     * a second tab within a minute opens the order the first one made instead of making another.
     */
    public function again(Request $request, FarmOrder $order): RedirectResponse|JsonResponse
    {
        $this->authorizeOrder($request, $order);
        if ($guest = $this->guestBlocked($request)) {
            return $guest;
        }
        abort_unless($order->repeatable() && $order->modelFile, 404);
        $refuse = fn (string $error, string $text) => $request->expectsJson() ? response()->json(['error' => $error, 'message' => $text], 422) : back()->with('error', $text);
        $who = $request->user() ? 'u'.$request->user()->id : 's'.($this->session($request)?->id ?? '-');
        $key = 'farm-repeat:'.$order->id.':'.$who;

        try {
            $made = Cache::lock($key.':lock', 30)->block(20, function () use ($request, $order, $key) {
                $before = Cache::get($key);
                $fresh = $before ? FarmOrder::find((int) $before) : null;
                if ($fresh && $fresh->paid_at === null && $fresh->status !== FarmOrder::STATUS_CANCELLED) {
                    return [$fresh, null];
                }
                if ($limit = $this->guestLimit($request)) {
                    return [null, $limit];
                }
                [$new, $missing] = $this->repeatOf($request, $order);
                Cache::put($key, $new->id, 60);
                Track::event('order_created', $new->designerModel ?? $new->modelFile, array_filter(['order' => $new->id, 'kind' => 'repeat', 'from' => $order->id,
                    'tool' => $new->modelFile?->origin === 'tool' ? $new->modelFile->kind() : null]));

                return [$new, $missing ? 'missing' : 'made'];
            });
        } catch (FarmRefusal $e) {
            return $refuse($e->reason, $e->text());
        } catch (LockTimeoutException) {
            return $refuse('busy', __('farm.order.repeat_busy'));
        }
        [$new, $said] = $made;
        if (! $new) {
            return $request->expectsJson() ? response()->json(['error' => 'guest_limit', 'message' => $said], 429) : back()->with('error', $said);
        }
        if ($said) {
            $request->session()->flash('farm.repeated', __($said === 'missing' ? 'farm.order.repeat_missing' : 'farm.order.repeat_made'));
        }

        return $request->expectsJson()
            ? response()->json(['url' => route('farm.orders.show', $new)], 201)
            : redirect()->route('farm.orders.show', $new);
    }

    /**
     * The new order of "print again" and whether a colour of the old one is not loaded any more (the page then has
     * none ticked for it, the customer picks).
     *
     * @return array{0: FarmOrder, 1: bool}
     */
    private function repeatOf(Request $request, FarmOrder $order): array
    {
        $file = $order->modelFile;
        $card = $order->designer_model_id ? DesignerModel::find($order->designer_model_id) : null;
        abort_if($order->designer_model_id && ! $card?->isPrintable(), 404);
        $parts = $order->isByParts() ? array_column($order->partPlates(), 'color_id', 'part') : [];
        $changes = array_column($order->colorSlots(), 'color_id') ?: ($order->second_color_id ? [$order->second_color_id] : []);
        $pick = $this->preselect($file, (string) $order->quality, $order->material?->code, [
            'color' => $order->farm_color_id, 'changes' => $changes ?: null, 'by_parts' => $order->isByParts(), 'parts' => $parts ?: null,
            'cap' => true,   // the old spools fitted to one machine of today's farm, within its positions (a colour gone is `missing`)
        ]);
        $unit = collect(ModelValidator::UNITS)->search(fn ($v) => abs($v - (float) ($order->unit_scale ?: 1)) < 1e-6) ?: null;
        $new = $this->orders->create($request->user(), $file, (string) $order->quality, (string) $order->strength, $unit, (int) $order->copies, (float) ($order->scale ?: 1),
            $pick['color'], (string) $order->supports, null, $card, $order->catalog_model_id ? CatalogModel::shown()->find($order->catalog_model_id) : null,
            $pick['changes'] ?: null, $pick['by_parts'] ? $pick['parts'] : null, $order->material?->code, null, $request->user() ? null : $this->session($request),
            ['print_settings' => $order->print_settings ?: null, 'note' => $order->note],
            // the choices are those of an order already sliced and paid: this one is sliced at once, whatever the switch says
            true);
        // a colour asked for that did not make it to the new order: not loaded now (or not with the others on one machine)
        $missing = ($order->farm_color_id && $new->farm_color_id !== $order->farm_color_id)
            || array_values(array_filter($changes)) !== array_values(array_filter(array_column($new->colorSlots(), 'color_id')))
            || ($parts && array_map('intval', array_filter($parts)) !== array_map('intval', array_filter(array_column($new->partPlates(), 'color_id', 'part'))));

        return [$new, $missing];
    }

    /** "My prints" (/account/orders): every order of the account, optionally only those in one state. */
    public function index(Request $request): View
    {
        $filters = ['open', FarmOrder::STATUS_DONE, FarmOrder::STATUS_HANDED_OVER, FarmOrder::STATUS_CANCELLED, FarmOrder::STATUS_FAILED];
        $filter = in_array($request->query('status'), $filters, true) ? (string) $request->query('status') : null;
        $open = [FarmOrder::STATUS_AWAITING_CHOICES, FarmOrder::STATUS_UPLOADED, FarmOrder::STATUS_SLICED, FarmOrder::STATUS_PAID, FarmOrder::STATUS_QUEUED, FarmOrder::STATUS_PRINTING, FarmOrder::STATUS_STOPPED];

        return view('farm.orders', [
            'orders' => FarmOrder::with(['modelFile', 'color'])->where('user_id', $request->user()->id)->where('kind', FarmOrder::KIND_PRINT)
                ->when($filter, fn ($q) => $filter === 'open' ? $q->whereIn('status', $open) : $q->where('status', $filter))
                ->latest('id')->paginate(20)->withQueryString(),
            'balance' => $this->wallet->balance($request->user()),
            'filter' => $filter,
            'filters' => $filters,
        ]);
    }

    /**
     * A new order, sliced at once – or, for a big model, waiting for the choices first (OrderService::create,
     * docs/AL.md §11). From the calculator ("Print with us": `calc`, the calculation's settings and kind of plastic),
     * from the start page (`file`, or a designer's card), with the colours asked for or preselected (preselect); the
     * customer then picks material, settings and colours once, on the order page.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        if ($guest = $this->guestBlocked($request)) {
            return $request->expectsJson() ? response()->json(['error' => 'closed', 'message' => __('farm.refuse.closed')], 403) : $guest;
        }
        $data = $request->validate([
            'calc' => ['nullable', 'string', 'max:64'],
            'file' => ['required_without_all:calc,designer_model', 'nullable', 'uuid'],
            'quality' => ['nullable', 'string', 'max:12'],
            'strength' => ['nullable', 'string', 'max:12'],
            'unit' => ['nullable', 'in:'.implode(',', array_keys(ModelValidator::UNITS))],
            'copies' => ['nullable', 'integer', 'min:1', 'max:'.PlateLayout::MAX_COPIES],
            'scale' => ['nullable', 'numeric', 'min:0.25', 'max:'.config('pricing.max_scale', 4)],
            'color' => ['nullable', 'integer'],
            'second_color' => ['nullable', 'integer'],
            'change_color' => ['nullable', 'array', 'max:8'],
            'change_color.*' => ['nullable', 'integer'],
            'by_parts' => ['nullable', 'boolean'],
            'part_color' => ['nullable', 'array', 'max:16'],
            'part_color.*' => ['nullable', 'integer'],
            // a painted 3MF (docs/AL.md §14): its colours (by parts, a spool per colour; the default) or one colour
            'colors' => ['nullable', 'in:painted,one'],
            'supports' => ['nullable', 'in:auto,off'],
            'designer_model' => ['nullable', 'integer'],
            'catalog_model' => ['nullable', 'integer'],
            // straight from a tool's page (docs/AN.md §26): the kind of plastic picked there, as a calculation would name it
            'material' => ['nullable', 'string', 'max:20'],
            // … or a 3D file dropped on the home page's router, ordered straight away (docs/AN.md §27)
            'from' => ['nullable', 'in:tool,home'],
        ]);
        $card = isset($data['designer_model']) ? DesignerModel::with('profile')->find((int) $data['designer_model']) : null;
        $calc = isset($data['calc']) && ! $card ? Calculation::with('modelFile')->where('token', $data['calc'])->first() : null;
        if (isset($data['designer_model'])) {
            // the card's own file, whatever uuid the form carries; a card that is no longer printable cannot be ordered
            abort_unless($card && $card->isPrintable(), 404);
            $file = $card->modelFile;
        } else {
            // the calculation's own model, whatever uuid the form carries
            abort_if(isset($data['calc']) && ! $calc?->modelFile, 404);
            $file = $calc?->modelFile ?? ModelFile::where('uuid', (string) $data['file'])->firstOrFail();
            // a shared calculation link is an invitation to print: the token authorizes the order and the
            // file stays with its owner (a guest got a silent 403 from a shared /c/ link, 22 Nov 2026)
            // … and so is the link of a statue made from a photo (a bust, a figure, a pet; ?generation=…): whoever got it may order
            // the print, the model stays its maker's (Roman 10 Dec 2026: a dog bust made for a Facebook enquiry; before, the
            // stranger's "Objednat" fell back to the old calculator). Its uuid is only known through the link
            $sharedStatue = ! $calc && ! $this->ownsFile($request, $file) && app(StatuePrice::class)->kindOf($file) !== null;
            if ((! $calc || $this->ownsFile($request, $file)) && ! $sharedStatue) {
                $this->claim($request, $file);
            }
        }
        // a giant statue above the inquiry line is sold by an offer (GiantInquiries, Roman 5 Dec 2026): never ordered straight
        if (! $card && GiantStatue::isGiantFile($file)) {
            $inquiries = app(GiantInquiries::class);
            $czk = $inquiries->threshold() > 0 ? $inquiries->calculated($file, $request->user(), $this->session($request), $data['material'] ?? null) : null;
            if ($czk === null ? $inquiries->threshold() > 0 : $inquiries->asks($czk)) {
                return $request->expectsJson() ? response()->json(['error' => 'giant_inquiry', 'message' => __('giant.inquiry.needed')], 422) : back()->with('error', __('giant.inquiry.needed'));
            }
        }
        // a design changed in its tool and sent again: the visitor's waiting order of that tool takes the new file
        // instead of another order being made (no pile of orders nobody asked a price for, no count against the limits)
        $replace = $card ? null : $this->replaceable($request, $file);
        if (! $replace && ($text = $this->guestLimit($request))) {
            return $request->expectsJson() ? response()->json(['error' => 'guest_limit', 'message' => $text], 429) : back()->withInput()->with('error', $text);
        }
        $inspiration = isset($data['catalog_model']) && ! $card ? CatalogModel::shown()->find((int) $data['catalog_model']) : null;
        // what the calculation was made with, unless the form names it
        $from = $calc ? $this->fromCalculation($calc) : [];
        $quality = (string) ($data['quality'] ?? $from['quality'] ?? 'standard');
        $material = $from['material'] ?? ($data['material'] ?? null);
        $pick = $this->preselect($file, $quality, $material, [
            'color' => $data['color'] ?? null,
            'changes' => $data['change_color'] ?? (isset($data['second_color']) ? [$data['second_color']] : null),
            // "in one colour" is a wish of a painted file; on any other it decides nothing (an old link must not switch a design's parts off)
            'by_parts' => $request->has('by_parts') ? $request->boolean('by_parts') : (($data['colors'] ?? null) === 'one' && PaintedColors::painted($file) ? false : null),
            'parts' => $data['part_color'] ?? null,
        ]);

        try {
            $order = $this->orders->create($request->user(), $file, $quality, (string) ($data['strength'] ?? $from['strength'] ?? 'standard'), $data['unit'] ?? null,
                (int) ($data['copies'] ?? $from['copies'] ?? 1), (float) ($data['scale'] ?? $from['scale'] ?? 1), $pick['color'], (string) ($data['supports'] ?? $from['supports'] ?? 'auto'), null, $card, $inspiration,
                $pick['changes'] ?: null, $pick['by_parts'] ? $pick['parts'] : null, $material, $calc, $request->user() ? null : $this->session($request), [], false, $replace);
            // one event per order: the design that takes a waiting order's place made none. `kind` tool = made straight
            // from a tool's page, the calculation left out (the funnel counts it as the price step too, Funnel::PATHS)
            if (! $replace) {
                Track::event('order_created', $card ?? $order->modelFile, array_filter(['order' => $order->id, 'tool' => $order->modelFile?->origin === 'tool' ? $order->modelFile->kind() : null,
                    'kind' => $data['from'] ?? null]));
            }
        } catch (FarmRefusal $e) {
            return $request->expectsJson()
                ? response()->json(['error' => $e->reason, 'message' => $e->text()], 422)
                : back()->withInput()->with('error', $e->text());
        }

        return $request->expectsJson()
            ? response()->json(['url' => route('farm.orders.show', $order)], 201)
            : redirect()->route('farm.orders.show', $order);
    }

    /**
     * The visitor's own order that a new design of the same tool may take over (docs/AN.md §26): waiting for the
     * choices, never sliced, not paid, made for a design of that tool. Editing in the tool and coming back to the order
     * then keeps one order (the same address) instead of leaving a row per try. An order whose price was asked for once
     * is a real one and stays; so does everything while orders are sliced at once (the switch off).
     */
    private function replaceable(Request $request, ModelFile $file): ?FarmOrder
    {
        $user = $request->user();
        $session = $this->session($request);
        if (! OrderService::sliceOnDemand() || $file->origin !== 'tool' || (! $user && ! $session)) {
            return null;
        }

        // a series of trophies (docs/AX.md §19) is an order of many pieces: a single design never takes its place
        return FarmOrder::where('kind', FarmOrder::KIND_PRINT)->where('status', FarmOrder::STATUS_AWAITING_CHOICES)->where('slice_run', 0)
            ->whereNull('paid_at')->whereNull('designer_model_id')->whereNull('series')
            ->when($user, fn ($q) => $q->where('user_id', $user->id), fn ($q) => $q->whereNull('user_id')->where('anonymous_session_id', $session->id))
            ->whereHas('modelFile', fn ($q) => $q->where('origin', 'tool')->where('origin_ref', $file->origin_ref))
            ->latest('id')->first();
    }

    public function show(Request $request, FarmOrder $order): View
    {
        $this->authorizeOrder($request, $order);

        $order->load(['modelFile', 'color', 'printer', 'material']);

        $user = $request->user();
        // an admin looks at the page the way a customer gets it (?view=customer) until switched back (?view=admin):
        // kept in the session, the page's later answers (describe) follow it
        if ($user?->isAdmin() && in_array($request->query('view'), ['customer', 'admin'], true)) {
            $request->session()->put(self::CUSTOMER_VIEW, $request->query('view') === 'customer');
        }
        $point = (array) $user?->pickup_point;

        return view('farm.order', [
            'order' => $order,
            // null for a customer; for an admin whether the page is shown the customer's way
            'customerView' => $user?->isAdmin() ? $this->customerView($request) : null,
            'packetaKey' => (string) config('services.packeta.api_key'),
            // what the delivery form starts with: the address and the favourite pickup point of the profile (a guest: empty)
            'prefill' => [
                'name' => (string) $user?->recipientName(), 'phone' => (string) $user?->phone, 'street' => (string) $user?->street, 'city' => (string) $user?->city,
                'zip' => (string) $user?->zip, 'country' => strtoupper((string) ($user?->country ?: 'CZ')), 'country_known' => (bool) $user?->country,
                'point' => ! empty($point['id']) ? ['id' => (string) $point['id'], 'name' => (string) ($point['name'] ?? ''), 'carrier_id' => (string) ($point['carrier_id'] ?? ''), 'country' => strtoupper((string) ($point['country'] ?? ''))] : null,
                // a guest's e-mail for the card payment, as typed last time in this browser
                'email' => $user ? null : (string) $request->session()->get('farm.guest_email', ''),
                // the e-mail of a delivery to agree (Shipping::INDIVIDUAL) starts as the account's
                'contact_email' => (string) $user?->email,
            ],
            // a guest on the page: no credit, no "my prints"; the card payment asks for the e-mail
            'guest' => $user === null,
            'card' => $order->designer_model_id ? $order->designerModel?->load(['profile', 'images']) : null,
            'modelHidden' => $order->hidesModelFrom($request->user()),
            'state' => $this->describe($order, $request),
            // a tile of a map ordered in its colours: the map's other tiles with their orders (MapTileOrders)
            'mapTiles' => $order->modelFile?->toolChangerOnly() ? app(MapTileOrders::class)->siblings($order) : [],
            // the quality buttons name the layer this order's machine really prints (a finer nozzle, a finer ladder)
            'settings' => $this->withPrinterLayers($this->settings->all(), $order->printer),
            // the words the customer wrote next to this file on the home page's router (docs/AN.md §22 F): the order's note starts with them
            'intakeNote' => $this->intakeNote($request, $order),
        ]);
    }

    /** The latest words left with this order's file on the home page's router by the same visitor, for the note of the order. */
    private function intakeNote(Request $request, FarmOrder $order): ?string
    {
        if (! $order->model_file_id) {
            return null;
        }
        $user = $request->user();
        $session = $this->session($request);
        if (! $user && ! $session) {
            return null;
        }

        return Intake::where('model_file_id', $order->model_file_id)->whereNotNull('text')
            ->where(fn ($q) => $q->when($user, fn ($w) => $w->where('user_id', $user->id))->when($session, fn ($w) => $w->orWhere('anonymous_session_id', $session->id)))
            ->latest('id')->value('text');
    }

    /** Polled by the order page. */
    /** What the customer watches while the order is being prepared, in the order it happens. */
    private const STAGES = ['loading', 'repairing', 'orienting', 'placing', 'slicing'];

    /** While the model is being checked, the preparing tool says what it is doing right now (farm_tool.py). */
    private function stageOf(FarmOrder $order): ?string
    {
        if ($order->stage !== 'checking') {
            return $order->stage;
        }
        $file = Storage::disk(config('farm.disk'))->path($order->dir().'/print.stl.stage');
        $now = is_file($file) ? trim((string) @file_get_contents($file)) : '';

        return in_array($now, self::STAGES, true) ? $now : 'loading';
    }

    public function status(Request $request, FarmOrder $order): JsonResponse
    {
        $this->authorizeOrder($request, $order);
        // the price asked for on this page is on it now: the same mark the calculator leaves with its exact price, once
        // per model and only for its owner (the funnel's "saw the exact price", docs/AN.md §26)
        // … or priced before the slice, at once (docs/AN.md §27)
        if (OrderService::sliceOnDemand() && (($order->status === FarmOrder::STATUS_SLICED && $order->paid_at === null) || OrderService::quoting($order)) && $order->modelFile) {
            Track::outcome('price_shown', $order->modelFile, array_filter(['kind' => 'order', 'tool' => $order->modelFile->origin === 'tool' ? $order->modelFile->kind() : null]));
        }

        return response()->json($this->describe($order, $request));
    }

    public function reslice(Request $request, FarmOrder $order): JsonResponse
    {
        $this->authorizeOrder($request, $order);
        $data = $request->validate([
            'quality' => ['required', 'string', 'max:12'],
            'strength' => ['required', 'string', 'max:12'],
            'unit' => ['nullable', 'in:'.implode(',', array_keys(ModelValidator::UNITS))],
            'copies' => ['nullable', 'integer', 'min:1', 'max:'.PlateLayout::MAX_COPIES],
            'scale' => ['nullable', 'numeric', 'min:0.25', 'max:'.config('pricing.max_scale', 4)],
            'supports' => ['nullable', 'in:auto,off'],
            'slot' => ['nullable', 'integer'],
            // the "advanced" numbers (PrintSettings::FIELDS); an empty field means the preset
            'settings' => ['nullable', 'array'],
            'settings.infill' => ['nullable', 'integer', 'min:5', 'max:100'],
            'settings.walls' => ['nullable', 'integer', 'min:1', 'max:6'],
            'settings.top' => ['nullable', 'integer', 'min:0', 'max:10'],
            'settings.bottom' => ['nullable', 'integer', 'min:0', 'max:10'],
            'settings.ironing' => ['nullable', 'in:'.implode(',', PrintSettings::CHOICES['ironing'])],
            'by_parts' => ['nullable', 'boolean'],
            // the spools picked for the parts so far: they travel with the first colour (one machine's only)
            'part_slots' => ['nullable', 'array', 'max:16'], 'part_slots.*' => ['nullable', 'integer'],
        ]);
        try {
            $this->orders->reslice($order, $data['quality'], $data['strength'], $data['unit'] ?? null, isset($data['copies']) ? (int) $data['copies'] : null, isset($data['scale']) ? (float) $data['scale'] : null, $data['supports'] ?? null, isset($data['slot']) ? (int) $data['slot'] : null,
                $request->exists('settings') ? (array) $request->input('settings', []) : null,   // [] = back to the presets, absent = leave as they are
                $request->has('by_parts') && $data['by_parts'] !== null ? (bool) $data['by_parts'] : null,
                isset($data['part_slots']) ? array_map('intval', (array) $data['part_slots']) : null);
        } catch (FarmRefusal $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->text()], 422);
        }

        return response()->json($this->describe($order->refresh(), $request));
    }

    /** What the order would cost with this colour, this kind of delivery and this country. The page asks; it never adds up itself. */
    public function quote(Request $request, FarmOrder $order): JsonResponse
    {
        $this->authorizeOrder($request, $order);
        $data = $request->validate([
            'slot' => ['required', 'integer'], 'delivery' => ['required', 'string', 'max:20'], 'country' => ['nullable', 'string', 'size:2'],
            // the second, change and part spools chosen so far: when they sit in another machine that holds the first
            // colour too, the price is the one of that machine (the order goes there at payment)
            'change_slots' => ['nullable', 'array', 'max:8'], 'change_slots.*' => ['nullable', 'integer'],
            'part_slots' => ['nullable', 'array', 'max:16'], 'part_slots.*' => ['nullable', 'integer'],
        ]);
        try {
            $quoting = OrderService::quoting($order);
            $first = $order->status === FarmOrder::STATUS_SLICED || $quoting ? FarmPrinterSlot::find((int) $data['slot']) : null;
            $offer = $first ? $this->orders->machineFor($order, $first, array_merge(array_values((array) ($data['change_slots'] ?? [])), array_values($order->isGiant() ? [] : (array) ($data['part_slots'] ?? [])))) : null;   // a giant statue: one colour, no part spools
            // a series of trophies: its pieces have their own spools, the slot only names the colour shown (OrderFlow::pay)
            if ($order->isSeries() && $first?->color && $first->printer) {
                $offer = ['slot' => $first, 'color' => $first->color, 'printer' => $first->printer, 'enough' => true];
            }
        } catch (FarmRefusal $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->text()], 422);   // spools of two machines, say
        }
        if (! $offer) {
            return response()->json(['error' => 'color_gone', 'message' => __('farm.refuse.color_gone')], 422);
        }
        $currency = $this->currencyFor($order, $request);
        $country = strtoupper((string) ($data['country'] ?? 'CZ'));
        if (! in_array($data['delivery'], $this->shipping->modes($order), true) || (! Shipping::isLocal($data['delivery']) && ($this->shipping->tooBig($order)
            || $this->shipping->price($data['delivery'], $country, $this->shipping->parcelGrams($order), $currency) === null))) {
            return response()->json(['error' => 'delivery_country', 'message' => __('farm.refuse.delivery_country')], 422);
        }
        if ($data['delivery'] === Shipping::LETTER && ! $this->shipping->letterFits($order)) {
            return response()->json(['error' => 'delivery_letter', 'message' => __('farm.refuse.delivery_letter')], 422);
        }
        $price = $quoting ? $this->orders->quoteFor($order, $offer['printer'], $data['delivery'], $offer['color']->material, $country, $currency)
            : $this->orders->priceFor($order, $offer['printer'], $data['delivery'], $offer['color']->material, $country, $currency);

        return response()->json(['price' => $price, 'total' => $price['total'], 'currency' => $currency]);
    }

    public function pay(Request $request, FarmOrder $order, OrderFlow $flow, FarmVideos $videos): JsonResponse
    {
        $this->authorizeOrder($request, $order);
        // credit is an account's: a guest's order (or one somebody else holds) pays by card
        abort_if($order->user_id !== $request->user()->id && ! $request->user()->isAdmin(), 403);
        $data = $request->validate(self::payRules(), ['terms.accepted' => __('farm.refuse.terms')]);
        Track::event('checkout_started', $order->modelFile, ['order' => $order->id, 'kind' => 'credit']);

        try {
            return $this->payFromRequest($request, $order, $flow, $videos, $data);
        } catch (InsufficientCredit $e) {
            // the top-up page asks for what is missing, in the currency the order is priced in
            return response()->json(['error' => 'credit', 'message' => __('farm.refuse.credit', ['missing' => $e->missingMoney()->format()]), 'missing' => $e->missing(), 'topup_url' => route('account.credit', ['need' => $e->missing(), 'back' => $order->token])], 402);
        } catch (FarmRefusal $e) {
            // refused with the money there (the price moved, the spool is gone): a failure of the payment step, not of the card
            Track::event('failed', $order->modelFile, ['step' => 'pay', 'code' => $e->reason, 'order' => $order->id]);

            return response()->json(['error' => $e->reason, 'message' => $e->text()] + $e->data, 422);
        }
    }

    /**
     * The smallest amount the gateway takes in this currency (config farm.payments.min_charge; Stripe refuses less than
     * about 0.50 USD): a shortfall under it is charged as this much and the rest stays as credit.
     */
    public static function minCharge(string $currency): float
    {
        return max(0.0, (float) (config('farm.payments.min_charge.'.strtoupper($currency)) ?? 0));
    }

    /**
     * "Pay by card": the same choices as a payment from credit. With enough credit the order is simply paid; otherwise
     * what is missing is paid at the gateway (a Payment for this order that remembers the choices), the customer comes
     * back to this page, and the webhook tops the credit up and pays the order with those choices (OrderFlow::payFromCard).
     */
    public function checkout(Request $request, FarmOrder $order, OrderFlow $flow, FarmVideos $videos, PaymentGateway $gateway): JsonResponse
    {
        $this->authorizeOrder($request, $order);
        // a guest's order is paid with an e-mail: the webhook makes the account (or finds the e-mail's) before the money is credited
        $guest = $order->isGuest();
        $data = $request->validate(self::payRules() + ($guest ? ['email' => ['required', 'email:rfc', 'max:190']] : []), ['terms.accepted' => __('farm.refuse.terms')]);
        Track::event('checkout_started', $order->modelFile, ['order' => $order->id, 'kind' => 'card']);
        if ($guest) {
            $data['email'] = strtolower(trim((string) $data['email']));
            $request->session()->put('farm.guest_email', $data['email']);
        }

        // a guest's e-mail that belongs to an account which already used a code made for one use per account: said before any money is asked for
        if ($guest && $order->promo_code_id && ($code = $order->promoCode) && app(Coupons::class)->enabled()
            && ($reason = app(Coupons::class)->problemForEmail($code, $order, $data['email'])) !== null) {
            return response()->json(['error' => 'promo_'.$reason, 'message' => __('farm.promo.refuse.'.$reason)], 422);
        }

        // an e-mail of an account kept in another currency: the order is priced in that one from here on (currencyFor), so
        // the first press ends in price_changed and the page shows the new total; nothing goes to the gateway before the customer confirms it
        $accountCurrency = $guest ? $this->guestAccountCurrency($request) : null;
        $switched = $accountCurrency !== null && $accountCurrency !== Currency::current();

        try {
            // a guest's order holds no credit (Wallet::hold): the card pays all of it
            return $this->payFromRequest($request, $order, $flow, $videos, $data);
        } catch (InsufficientCredit $e) {
            // whole crowns or euros, never under the gateway's smallest charge; what is over the shortfall stays as credit
            $amount = max((float) ceil($e->missing()), self::minCharge($e->currency));
            $payment = Payment::create([
                'user_id' => $order->user_id, 'farm_order_id' => $order->id, 'gateway' => $gateway->name(), 'purpose' => Payment::PURPOSE_ORDER,
                'amount' => $amount, 'currency' => $e->currency, 'status' => Payment::STATUS_PENDING,
                'context' => array_filter($data, fn ($v) => $v !== null) + ['ip' => $request->ip(), 'currency' => $this->currencyFor($order, $request), 'video_consent' => $request->boolean('video_consent'), 'locale' => app()->getLocale()],
            ]);
            try {
                $url = $gateway->checkoutUrl($payment->load('user'), route('farm.orders.show', ['order' => $order, 'paid' => $payment->id]), route('farm.orders.show', $order));
            } catch (\Throwable $ex) {
                Log::error('Order checkout failed', ['payment' => $payment->id, 'error' => $ex->getMessage()]);
                $payment->update(['status' => Payment::STATUS_FAILED]);
                Track::event('failed', $order->modelFile, ['step' => 'checkout', 'code' => 'gateway', 'order' => $order->id]);

                return response()->json(['error' => 'gateway', 'message' => __('farm.credit.gateway_down')], 503);
            }

            return response()->json(['checkout_url' => $url, 'amount' => $amount, 'currency' => $e->currency]);
        } catch (FarmRefusal $e) {
            Track::event('failed', $order->modelFile, ['step' => 'checkout', 'code' => $e->reason, 'order' => $order->id]);
            // the same refusal (the page asks the price again), told with the reason: the currency changed under the customer
            $message = $switched && $e->reason === 'price_changed' ? __('farm.refuse.account_currency', ['currency' => $accountCurrency] + $e->data) : $e->text();

            return response()->json(['error' => $e->reason, 'message' => $message] + $e->data, 422);
        }
    }

    /**
     * The rest of a giant statue's price (docs/AW.md §E.4): from credit, or with `card` through the gateway when the credit lacks it (the payment
     * carries `rest` and OrderFlow::payFromCard pays the rest from it). The page sends the amount it showed.
     */
    public function rest(Request $request, FarmOrder $order, OrderFlow $flow, PaymentGateway $gateway): JsonResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($order->isGiant() && $order->user_id !== null, 404);
        $data = $request->validate(['expected' => ['nullable', 'numeric'], 'card' => ['nullable', 'boolean']]);
        Track::event('checkout_started', $order->modelFile, ['order' => $order->id, 'kind' => 'rest']);
        try {
            $flow->payRest($order, isset($data['expected']) ? (float) $data['expected'] : null);
        } catch (InsufficientCredit $e) {
            if (! $request->boolean('card')) {
                return response()->json(['error' => 'credit', 'message' => __('farm.refuse.credit', ['missing' => $e->missingMoney()->format()]), 'missing' => $e->missing(), 'topup_url' => route('account.credit', ['need' => $e->missing(), 'back' => $order->token])], 402);
            }
            $amount = max((float) ceil($e->missing()), self::minCharge($e->currency));
            $payment = Payment::create([
                'user_id' => $order->user_id, 'farm_order_id' => $order->id, 'gateway' => $gateway->name(), 'purpose' => Payment::PURPOSE_ORDER,
                'amount' => $amount, 'currency' => $e->currency, 'status' => Payment::STATUS_PENDING,
                'context' => ['rest' => true, 'ip' => $request->ip(), 'locale' => app()->getLocale()],
            ]);
            try {
                $url = $gateway->checkoutUrl($payment->load('user'), route('farm.orders.show', ['order' => $order, 'paid' => $payment->id]), route('farm.orders.show', $order));
            } catch (\Throwable $ex) {
                Log::error('Rest checkout failed', ['payment' => $payment->id, 'error' => $ex->getMessage()]);
                $payment->update(['status' => Payment::STATUS_FAILED]);

                return response()->json(['error' => 'gateway', 'message' => __('farm.credit.gateway_down')], 503);
            }

            return response()->json(['checkout_url' => $url, 'amount' => $amount, 'currency' => $e->currency]);
        } catch (FarmRefusal $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->text()] + $e->data, 422);
        }

        return response()->json($this->describe($order->refresh(), $request));
    }

    /**
     * What the order page says of a giant statue's money and approval (docs/AW.md §E): `deposit` {share, amount, rest, rest_paid_at}
     * (null for everything else and below the deposit line) and `giant_quote` {parts, grams, days, approval, parcel}. The progress of
     * the pieces is the farm side's (`giant`).
     *
     * @return array<string, mixed>
     */
    private function giantState(FarmOrder $order): array
    {
        if (! $order->isGiant()) {
            return ['deposit' => null, 'giant_quote' => null];
        }
        $g = (array) ($order->price['giant'] ?? []);

        return [
            'deposit' => is_array($g['deposit'] ?? null) ? $g['deposit'] : null,
            'giant_quote' => ['parts' => (int) ($g['parts'] ?? $order->plates), 'grams' => (float) ($g['grams'] ?? $order->est_grams), 'days' => (int) ($g['days'] ?? 0), 'approval' => true, 'parcel' => (bool) ($g['parcel'] ?? false),
                'kind' => MapVillage::isCompositionFile($order->modelFile) ? 'map' : 'statue'],
        ];
    }

    /** @return array<string, list<string>> */
    private static function payRules(): array
    {
        return [
            'slot' => ['required', 'integer'],
            'second_slot' => ['nullable', 'integer'],
            'change_slots' => ['nullable', 'array', 'max:8'],
            'change_slots.*' => ['nullable', 'integer'],
            'part_slots' => ['nullable', 'array', 'max:16'],
            'part_slots.*' => ['nullable', 'integer'],
            'delivery' => ['required', 'string', 'max:20'],
            'terms' => ['accepted'],
            'expected_total' => ['required', 'numeric'],
            'note' => ['nullable', 'string', 'max:500'],
            // the recipient, for a parcel: checked against the kind of delivery in App\Domain\Farm\Shipping
            'address' => ['nullable', 'array'],
            'address.name' => ['nullable', 'string', 'max:120'],
            'address.street' => ['nullable', 'string', 'max:160'],
            'address.city' => ['nullable', 'string', 'max:120'],
            'address.zip' => ['nullable', 'string', 'max:12'],
            'address.country' => ['nullable', 'string', 'size:2'],
            'address.phone' => ['nullable', 'string', 'max:30'],
            // a delivery to agree with the operator (Shipping::INDIVIDUAL): where the operator writes
            'address.email' => ['nullable', 'email:rfc', 'max:190'],
            'address.point' => ['nullable', 'array'],
            'address.point.id' => ['nullable', 'string', 'max:40'],
            'address.point.name' => ['nullable', 'string', 'max:200'],
            'address.point.carrier_id' => ['nullable', 'string', 'max:40'],
            'address.point.country' => ['nullable', 'string', 'size:2'],
            'video_consent' => ['nullable', 'boolean'],
            // the terms agreed by the button in Maty's talk: where, and the version of the wording (docs/AN.md §30.3)
            'terms_via' => ['nullable', 'in:maty'],
            'terms_version' => ['nullable', 'regex:/^[a-f0-9]{8}$/'],
        ];
    }

    /**
     * Pays the order from credit with the validated choices and answers with its new state.
     *
     * @throws InsufficientCredit
     * @throws FarmRefusal
     */
    private function payFromRequest(Request $request, FarmOrder $order, OrderFlow $flow, FarmVideos $videos, array $data): JsonResponse
    {
        $flow->pay($order, FarmPrinterSlot::findOrFail($data['slot']), $data['delivery'], $data['address'] ?? null, true, $request->ip(), (float) $data['expected_total'], $data['note'] ?? null, isset($data['second_slot']) ? (int) $data['second_slot'] : null, $this->currencyFor($order, $request), isset($data['change_slots']) ? array_map('intval', array_values($data['change_slots'])) : null, isset($data['part_slots']) ? array_map('intval', (array) $data['part_slots']) : null);
        if ($request->boolean('video_consent')) {
            $videos->setConsent($order, true);
        }
        OrderFlow::termsVia($order, $data);
        $order->refresh();
        Track::event('order_paid', $order->designer_model_id ? $order->designerModel : $order->modelFile, array_filter(['order' => $order->id, 'value' => (float) $order->price_total, 'currency' => (string) $order->currency, 'kind' => 'credit', 'tool' => $order->modelFile?->origin === 'tool' ? $order->modelFile->kind() : null, 'event_id' => 'order-'.$order->id]));
        app(SocialPublisher::class)->conversion('order_paid', 'order-'.$order->id, $request, (string) $order->user?->email, ['value' => (float) $order->price_total, 'currency' => (string) $order->currency]);

        return response()->json($this->describe($order->refresh(), $request));
    }

    /** The customer's YouTube switch on the order page: allow the time-lapse on the channel, or take it back (deletes it there). */
    public function videoConsent(Request $request, FarmOrder $order, FarmVideos $videos): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($order->user_id === $request->user()?->id && $order->kind === FarmOrder::KIND_PRINT, 403);
        $consent = $request->boolean('consent');
        $videos->setConsent($order, $consent);

        return back()->with('status', __($consent ? 'youtube.order.saved_on' : 'youtube.order.saved_off'));
    }

    public function cancel(Request $request, FarmOrder $order, OrderFlow $flow): JsonResponse|RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        if (! $order->cancellableByCustomer()) {
            return response()->json(['error' => 'locked', 'message' => __('farm.refuse.locked')], 422);
        }
        // a start command on its way to the printer, or a print the agent lost sight of: only the operator can stop that
        if ($order->status !== FarmOrder::STATUS_PRINTING && $order->printJobs()->whereIn('status', ['sent', 'printing', 'paused', 'unknown'])->exists()) {
            return response()->json(['error' => 'locked', 'message' => __('farm.refuse.locked')], 422);
        }
        $flow->move($order, FarmOrder::STATUS_CANCELLED, 'user', $request->user()?->id);

        return $request->expectsJson() ? response()->json($this->describe($order->refresh(), $request)) : redirect()->route('farm.orders');
    }

    /** The model as it will be printed (repaired, scaled, turned): what the viewer shows. */
    public function model(Request $request, FarmOrder $order, PreviewMesh $previews): BinaryFileResponse
    {
        $this->authorizeOrder($request, $order);
        abort_if($order->hidesModelFrom($request->user()), 403);
        $path = $order->absolutePrintStlPath() ?: $order->modelFile?->absoluteStlPath();
        abort_unless($path && is_file($path), 404);

        return MeshResponse::make($request, $previews->of($path)['path'] ?? $path, maxAge: 60);
    }

    /** One part of an order printed by parts, as its own plate will print it (prepared: repaired, scaled, turned). */
    public function partModel(Request $request, FarmOrder $order, string $part, PreviewMesh $previews): BinaryFileResponse
    {
        $this->authorizeOrder($request, $order);
        abort_if($order->hidesModelFrom($request->user()), 403);
        $plate = collect($order->partPlates())->firstWhere('part', $part);
        $path = $plate ? $order->absolutePartStlPath($plate) : null;
        abort_unless($path, 404);

        // all the parts together are about one light copy
        return MeshResponse::make($request, $previews->of($path, [], intdiv((int) config('engines.mesh.preview_target'), max(1, count($order->partPlates()))))['path'] ?? $path, maxAge: 60);
    }

    /** Support structures of the slice, as line segments for the 3D preview. */
    public function supports(Request $request, FarmOrder $order): BinaryFileResponse
    {
        $this->authorizeOrder($request, $order);
        $path = $order->absoluteSupportsPath();
        abort_unless($path, 404);

        return response()->file($path, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, max-age=60']);
    }

    /** The assembly plan of a giant statue (GiantPlan). */
    public function assembly(Request $request, FarmOrder $order, GiantPlan $plan): Response
    {
        $this->authorizeOrder($request, $order);
        abort_unless($order->paid_at !== null && GiantMap::has($order), 404);

        return response($plan->pdf($order), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="matplace-'.$order->number.'-plan.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    /**
     * A giant statue on its page (App\Domain\Farm\GiantPrints): how many parts are printed, the statue from the front with
     * the printed parts filled in, the assembly plan, how it will leave. Null for every other order.
     */
    private function giantOf(FarmOrder $order): ?array
    {
        if (! $order->isGiant()) {
            return null;
        }
        $parts = app(GiantPrints::class)->parts($order);
        $state = array_column($parts, 'state', 'part');
        $front = GiantMap::front($order->modelFile);
        // a map composed of tiles is ordered the same way (docs/W.md section 12): its grid from above, the tiles by their marks
        $map = MapVillage::isCompositionFile($order->modelFile);
        $marks = $map ? array_column((array) ($order->modelFile->tool_params['report']['map'] ?? []), 'label', 'n') : [];
        $done = count(array_filter($parts, fn ($p) => $p['state'] === 'done'));
        $printing = count(array_filter($parts, fn ($p) => $p['state'] === 'printing'));
        $total = count($parts) ?: count((array) $order->part_plates);
        $finish = $order->paid_at !== null && in_array($order->status, GiantPrints::RUNNING, true) ? app(Dispatcher::class)->estimate($order, $this->settings) : null;

        return [
            'done' => $done, 'total' => $total, 'printing' => $printing, 'paid' => $order->paid_at !== null,
            'text' => __('giant_farm.progress', ['done' => $done, 'total' => $total]).($printing ? ' · '.__('giant_farm.printing_now', ['n' => $printing]) : ''),
            'finish' => match (true) {
                $order->status === FarmOrder::STATUS_PAID => __('giant_farm.waits_approval'),
                $finish !== null && $finish['blocked'] === null => __('giant_farm.finish', ['date' => now()->addMinutes($finish['finish_in'])->setTimezone((string) config('farm.operator_timezone', 'Europe/Prague'))->isoFormat('LL')]),
                default => null,
            },
            'front' => $front ? ['w' => $front['w'], 'h' => $front['h'], 'cells' => array_map(fn ($c) => ['x' => $c['x'], 'y' => $c['y'], 'w' => $c['w'], 'h' => $c['h'], 'n' => implode(', ', array_map(fn ($n) => $marks[$n] ?? $n, $c['n'])),
                'done' => count(array_filter($c['parts'], fn ($p) => ($state[$p] ?? null) === 'done')) / max(1, count($c['parts'])),
                'printing' => array_filter($c['parts'], fn ($p) => ($state[$p] ?? null) === 'printing') !== []], $front['cells'])] : null,
            'plan_url' => $order->paid_at !== null && GiantMap::has($order) ? route('farm.orders.assembly', $order) : null,
            'delivery' => Shipping::parcelTooHeavy($order) ? __($map ? 'giant_farm.map.delivery_heavy' : 'giant_farm.delivery_heavy') : null,
        ];
    }

    /**
     * A series of trophies on its page (TrophySeriesPrints): every piece with its line, colour and copies, the price of one piece, and once
     * paid how many are printed. Null for every other order.
     *
     * @return array<string, mixed>|null
     */
    private function seriesOf(FarmOrder $order): ?array
    {
        if (! $order->isSeries()) {
            return null;
        }
        $parts = app(TrophySeriesPrints::class)->parts($order);
        $fixed = (array) ($order->price['series'] ?? []);
        $count = TrophySeriesPrice::count($order);
        $average = isset($order->price['statue']['product_grams'], $fixed['total']) && $count > 0;

        return [
            'count' => $count, 'unit' => isset($fixed['unit']) ? (float) $fixed['unit'] : null, 'average' => $average,
            'unit_text' => $average ? Money::price((float) $fixed['total'])->times(1 / $count)->format() : (isset($fixed['unit']) ? Money::price((float) $fixed['unit'])->format() : null),
            'done' => count(array_filter($parts, fn ($p) => $p['state'] === 'done')), 'printing' => count(array_filter($parts, fn ($p) => $p['state'] === 'printing')), 'paid' => $order->paid_at !== null,
            'pieces' => array_map(fn (array $p) => $p + ['color_text' => $p['color'] ? TrophyColors::label($p['color']) : __('trophy.series_order.default_colors'), 'hex' => TrophyColors::hex($p['color'])], $parts),
        ];
    }

    /** Last camera picture of the customer's own print. */
    public function snapshot(Request $request, FarmOrder $order): BinaryFileResponse
    {
        $this->authorizeOrder($request, $order);
        $job = $order->latestJob();
        abort_unless($job && $job->snapshot_path && Storage::disk(config('farm.disk'))->exists($job->snapshot_path), 404);

        return response()->file(Storage::disk(config('farm.disk'))->path($job->snapshot_path), ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
    }

    /** Time-lapse of the customer's own finished print. */
    public function timelapse(Request $request, FarmOrder $order): BinaryFileResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($order->timelapse_path && Storage::disk(config('farm.disk'))->exists($order->timelapse_path), 404);

        return response()->file(Storage::disk(config('farm.disk'))->path($order->timelapse_path), ['Content-Type' => 'video/mp4', 'Cache-Control' => 'private, max-age=3600']);
    }

    /** The square Short of the customer's own print, to share (Instagram, TikTok, Shorts). */
    public function short(Request $request, FarmOrder $order): BinaryFileResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($order->timelapse_short_path && Storage::disk(config('farm.disk'))->exists($order->timelapse_short_path), 404);

        return response()->download(Storage::disk(config('farm.disk'))->path($order->timelapse_short_path), 'matplace-'.$order->number.'-short.mp4', [
            'Content-Type' => 'video/mp4', 'Cache-Control' => 'private, no-cache',
        ]);
    }

    public function terms(): View
    {
        return view('farm.terms', ['version' => $this->settings->get('terms_version')]);
    }

    /** The quality ladder as the given machine prints it: the layers follow its nozzle. */
    private function withPrinterLayers(array $settings, ?FarmPrinter $printer): array
    {
        if (! $printer) {
            return $settings;
        }
        foreach ($settings['qualities'] as $key => $q) {
            $settings['qualities'][$key]['layer_mm'] = $printer->layerFor((float) ($q['layer_mm'] ?? 0.2));
        }

        return $settings;
    }

    /**
     * The currency the order is shown and paid in. Paid: its own, for good. Not paid yet: the account's, or (no money
     * has moved on the account) the one its owner sees prices in right now.
     */
    private function currencyFor(FarmOrder $order, Request $request): string
    {
        if ($order->paid_at !== null) {
            return (string) $order->currency;
        }
        // a guest's order: the currency its visitor sees prices in, until the payment fixes it, or the one of the account
        // the typed e-mail belongs to (the card payment goes to that account, which keeps one currency for good)
        $mine = $order->user_id === null ? $request->user() === null : $request->user()?->id === $order->user_id;
        $owner = $order->user_id === null ? null : ($mine ? $request->user() : $order->user);
        $accountCurrency = $mine && $order->user_id === null ? $this->guestAccountCurrency($request) : null;

        return (string) ($owner?->currency ?: ($mine ? ($accountCurrency ?: Currency::current($owner)) : $order->currency));
    }

    /**
     * The currency of the account the e-mail a guest typed at the checkout belongs to, once money has moved on it. Null
     * without such an e-mail or account, or while the account has no currency yet. Without it the card would be paid
     * in the visitor's currency and the webhook could not credit the account (CurrencyMismatch): money taken, order unpaid.
     */
    private function guestAccountCurrency(Request $request): ?string
    {
        $email = $request->hasSession() ? strtolower(trim((string) $request->session()->get('farm.guest_email'))) : '';

        return $email === '' ? null : (User::where('email', $email)->value('currency') ?: null);
    }

    /**
     * The state of the discount code field: the code on the order, whether it takes anything off now, and why not when it
     * does not (a code that expired, a minimum not reached). Null while the codes are switched off.
     *
     * @return array<string, mixed>|null
     */
    private function promoState(FarmOrder $order): ?array
    {
        $coupons = app(Coupons::class);
        if (! $coupons->enabled()) {
            return null;
        }
        $code = $order->promo_code_id ? $order->promoCode : null;
        $problem = $code ? $coupons->problem($code, $order, Coupons::printCzkOf((array) $order->price ?: null)) : null;

        return [
            'code' => $code?->code,
            'applied' => isset($order->price['discount']),
            'problem' => $problem ? __('farm.promo.refuse.'.$problem, ['min' => Money::czk((float) $code->min_order_czk)->to((string) $order->currency)->format()]) : null,
            'editable' => $order->paid_at === null && in_array($order->status, [FarmOrder::STATUS_SLICED, FarmOrder::STATUS_UPLOADED, FarmOrder::STATUS_AWAITING_CHOICES], true),
        ];
    }

    /**
     * Apply a discount code to the order, or take it off (an empty code). The answer is the order's state, whose prices
     * are the ones priceFor makes with the code (the same number as the quote and the payment); a refusal says why.
     */
    public function promo(Request $request, FarmOrder $order, Coupons $coupons): JsonResponse
    {
        $this->authorizeOrder($request, $order);
        abort_unless($coupons->enabled(), 404);
        $data = $request->validate(['code' => ['nullable', 'string', 'max:40']]);
        $refuse = fn (string $reason, array $data = []) => response()->json(['error' => 'promo_'.$reason, 'message' => __('farm.promo.refuse.'.$reason, $data)], 422);
        if ($order->paid_at !== null || ! in_array($order->status, [FarmOrder::STATUS_SLICED, FarmOrder::STATUS_UPLOADED, FarmOrder::STATUS_AWAITING_CHOICES], true)) {
            return $refuse('locked');
        }
        $text = trim((string) ($data['code'] ?? ''));
        if ($text === '') {
            $order->forceFill(['promo_code_id' => null])->save();
        } else {
            $code = $coupons->find($text);
            if (! $code) {
                return $refuse('unknown');
            }
            if ($reason = $coupons->problem($code, $order, Coupons::printCzkOf((array) $order->price ?: null))) {
                return $refuse($reason, ['min' => Money::czk((float) $code->min_order_czk)->to($this->currencyFor($order, $request))->format()]);
            }
            $order->forceFill(['promo_code_id' => $code->id])->save();
        }
        $this->orders->reprice($order);

        return response()->json($this->describe($order->refresh(), $request));
    }

    /** Everything the order page needs, in one JSON object. */
    /** The admin asked to see the order's page as a customer does (show(), ?view=customer). */
    private function customerView(Request $request): bool
    {
        return $request->hasSession() && (bool) $request->session()->get(self::CUSTOMER_VIEW, false);
    }

    private function describe(FarmOrder $order, Request $request): array
    {
        $order->loadMissing(['color', 'printer', 'material', 'modelFile', 'slot.printer']);
        $currency = $this->currencyFor($order, $request);
        $this->orders->alignCurrency($order, $currency);
        // a discount code on the order: the stored price is the one priceFor makes now (a code that expired, or a switch turned off, since)
        if ($order->status === FarmOrder::STATUS_SLICED && $order->paid_at === null && ($order->promo_code_id || isset($order->price['discount']))) {
            $this->orders->reprice($order);
        }
        // priced before the slice (docs/AN.md §27): the waiting order's estimate and price as the page shows them now (the
        // customer's currency, a code applied or expired, the farm's rates)
        $quoting = OrderService::quoting($order);
        if ($quoting) {
            $order->forceFill(['currency' => $currency]);
            $this->orders->applyQuote($order);
        }
        $job = $order->latestJob();
        $check = (array) $order->check;
        // a design that must print on one plate takes only machines that change spools (an operator feeds one at a time)
        // so does a painted 3MF in its colours (docs/AL.md §14.8)
        $painted = $order->isByParts() && PaintedColors::painted($order->modelFile);
        $required = (bool) $order->modelFile?->onePlateRequired() || $painted;
        $sliced = $order->status === FarmOrder::STATUS_SLICED;
        // the colours are on offer once the price is known – and before any slice for a big model, which is sliced for
        // the colour the customer confirms (awaiting_choices) and again when the choices change while it runs (docs/AL.md §11)
        $choosing = $sliced || $order->awaitsChoices() || $order->sliceRestartable();
        // the customer picks a colour, the farm the machine: his page carries no spool codes at all; the admin sees where
        // every spool sits, in the operator's words ("Farm U #3 · ACE 3", FarmPrinterSlot::placeLabel, docs/AL.md §20)
        $admin = (bool) $request->user()?->isAdmin() && ! $this->customerView($request);
        $place = fn (FarmPrinterSlot $s): string => $s->placeLabel();
        $where = fn (FarmPrinterSlot $s): array => $admin ? ['code' => $place($s)] : [];
        // the spool positions of a machine once per page, however many colours list it (OrderService::positionsOf)
        $positionsOf = [];
        $positions = function (FarmPrinterSlot $f) use (&$positionsOf, $admin): array {
            $positionsOf[$f->id] ??= $this->orders->positionsOf($f);

            return array_map(fn (array $p) => $admin ? ['code' => $p['place']] + Arr::except($p, ['place']) : Arr::except($p, ['code', 'place']), $positionsOf[$f->id]);
        };
        // a design of more colours than one (a plate with a text, a picture in colours one on another, parts): the second
        // colours come from the machine of the first, so every machine holding the first colour is listed (`machines`)
        $multi = $order->wantedChanges() || $order->isByParts();
        // what every separately printed part takes once it was sliced (a purge line and a little reserve on top, as
        // availableSlots): a second spool short of that for a part says so (`short_for`), and the page greys it in that part's row
        $needs = collect($order->partPlates())->filter(fn (array $p) => (float) ($p['grams'] ?? 0) > 0)->mapWithKeys(fn (array $p) => [(string) $p['part'] => (float) $p['grams'] * 1.05 + 5]);
        $colors = $choosing
            ? $this->orders->availableColors($order, $required)->map(function ($r) use ($order, $sliced, $quoting, $required, $currency, $multi, $admin, $place, $where, $positions, $needs): array {
                // the spools of this colour that could print the order, this entry's own first: the admin's "Farm U #3 · ACE 3"
                $places = $r['spools']->map($place)->unique()->values()->all();

                return [
                    'slot' => $r['slot']->id, 'name' => $r['color']->displayName(), 'kind' => $r['color']->kindLabel(), ...$r['color']->look(), 'hex' => $r['color']->hex,
                    // a dual, a triple, a rainbow is a group of its own beside its kind of plastic ("PLA Silk dvoubarevné", docs/AL.md §27):
                    // `family` names that kind, so the page keeps the groups of one kind together
                    ...($r['color']->isPatterned() ? ['family' => $r['color']->material->label()] : []), 'finish' => $r['color']->material->finish, 'photo' => $r['color']->customerPhoto(),
                    // the page shows one tile per colour, its kinds of plastic as a switch inside: the colours of one tile share this key
                    'group' => Str::lower($r['color']->displayName()).'|'.(string) $r['color']->material->finish.($r['color']->isPatterned() ? '|'.$r['color']->patternKind() : ''),
                    'enough' => $r['enough'],
                    // the price for this colour's machine and kind once sliced, or before the slice from the estimate (binding,
                    // docs/AN.md §27); without either the page estimates a big model's from these rates
                    'price' => $price = $sliced ? $this->orders->priceFor($order, $r['printer'], Shipping::PICKUP, $r['color']->material, null, $currency)
                        : ($quoting ? $this->orders->quoteFor($order, $r['printer'], Shipping::PICKUP, $r['color']->material, null, $currency) : null), 'total' => $price['total'] ?? null,
                    'rates' => ['price_per_gram' => (float) $r['color']->material->price_per_gram, 'density' => (float) ($r['color']->material->density ?: 1.24),
                        'hourly_rate' => (float) ($r['printer']->hourly_rate ?? $this->settings->get('hourly_rate')), 'time_factor' => (float) ($r['printer']->time_factor ?: 1), 'weight_factor' => (float) ($r['printer']->weight_factor ?: 1)],
                    'starts_now' => $r['printer']->readyForAutoStart() && ! $this->settings->get('require_approval') && ! FarmState::holds($order),
                    // a plate with a raised text: the colours the text can have next to this colour of the plate – from every
                    // machine that holds this colour (the order goes where both spools are, machineFor); every colour once
                    'second' => ($multi ? $this->orders->secondSpoolsAcross($r['slot'], $order) : collect())
                        ->filter(fn ($s) => ! $required || $s->printer->printsColoursOf($order->modelFile))->values()
                        ->map(fn ($s) => ['slot' => $s->id, 'name' => $s->color->displayName(), 'kind' => $s->color->kindLabel(), ...$s->color->look(), 'hex' => $s->color->hex, 'finish' => $s->color->material->finish, 'photo' => $s->color->customerPhoto(), 'main' => $s->main_slot_id] + $where($s))->values()->all(),
                    'color_id' => $r['color']->id,
                    // more colours than one: every machine that holds this colour, with its first-colour slot and its other spools –
                    // the page offers each change or part the colours one machine holds together with the first colour and the other
                    // choices, and sends that one machine's slots (the customer picks colours, the farm the machine, docs/AL.md §19, §20)
                    'machines' => $multi ? $this->orders->firstsAcross($r['slot'], $order)
                        ->filter(fn ($f) => ! $required || $f->printer->printsColoursOf($order->modelFile))
                        ->map(fn ($f) => ['main' => $f->id, 'name' => $f->printer->name, 'key' => $f->printer->key,
                            // how many colours this machine takes and every one of its spool positions in the operator's order (the
                            // empty and the unfit ones too, each with its reason), for the chooser's machine card (docs/AL.md §19)
                            'limit' => $f->printer->colorLimit(), 'changer' => $f->printer->changesSpools(), 'positions' => $positions($f),
                            'colors' => $this->orders->secondSpools($f)
                                ->map(fn ($s) => ['slot' => $s->id, 'color_id' => $s->farm_color_id, 'name' => $s->color->displayName(), 'kind' => $s->color->kindLabel(), ...$s->color->look(), 'hex' => $s->color->hex, 'finish' => $s->color->material->finish, 'photo' => $s->color->customerPhoto(),
                                    'short_for' => $needs->filter(fn (float $g) => $s->availableGrams() < $g)->keys()->values()->all()] + $where($s))->values()->all()]
                            + ($admin ? ['code' => $place($f), 'printer_code' => $f->printer->shortCode()] : []))
                        ->values()->all() : [],
                    // the time, the weight and the price on the page were computed for this colour's machine and kind (before the
                    // slice every colour has its own price, nothing to recalculate)
                    'sliced' => $quoting || $r['printer']->id === $order->farm_printer_id && $r['color']->material->id === $order->farm_material_id
                        && ($order->farm_color_id === null || $order->farm_color_id === $r['color']->id),
                ] + ($admin ? ['code' => $places[0] ?? null, 'codes' => $places] : []);
            })
            // a colour short of filament for this print (greyed on the page) comes after the ones with enough
                ->sortBy(fn (array $c) => $c['enough'] ? 0 : 1)->values()->all()
            : [];
        // a series of trophies (docs/AX.md §19): every piece has its colours already; the order names the first piece's colour and offers no other
        if ($order->isSeries() && $colors) {
            $own = array_values(array_filter($colors, fn (array $c) => $c['slot'] === $order->farm_printer_slot_id || $c['color_id'] === $order->farm_color_id));
            $colors = array_map(fn (array $c) => ['enough' => true] + $c, $own ? [$own[0]] : [$colors[0]]);
        }

        // every change of the design: where, the colour it was designed in, and the spool chosen for it so far
        $stored = $order->colorSlots();
        $spools = $stored ? FarmPrinterSlot::with(['color', 'printer'])->whereIn('id', array_column($stored, 'slot_id'))->get()->keyBy('id') : collect();
        $changes = array_map(function (array $c) use ($stored, $spools, $admin): array {
            foreach ($stored as $s) {
                if (abs($s['z'] - $c['z']) < 0.005) {
                    $spool = $spools->get($s['slot_id']);

                    // the page paints the queued model in the spools' colours (`spool_hex`); the design's `hex` stays for the nearest-spool pick
                    return $c + ['slot_id' => $s['slot_id'], 'name' => $spool?->color?->displayName(), 'spool_hex' => $spool?->color?->hex, 'slot_code' => $admin ? $spool?->placeLabel() : null];
                }
            }

            return $c + ['slot_id' => null, 'name' => null, 'spool_hex' => null, 'slot_code' => null];
        }, $order->wantedChanges());
        // a map's colours by what they print (Stella, 20 Nov 2026: "Colour 2" says nothing): the plate first, then the
        // roads and the buildings of a city (the buildings alone where the roads are not raised), the terrain of a landscape
        $firstLabel = null;
        if ($order->modelFile?->origin === 'tool' && $order->modelFile->origin_ref === 'map' && $changes) {
            $type = (string) ($order->modelFile->tool_params['type'] ?? 'city');
            $names = $type === 'landscape' ? ['terrain'] : (count($changes) >= 2 ? ['roads', 'buildings'] : ['buildings']);
            if (count($names) === count($changes)) {
                $firstLabel = __('map.part.base');
                $changes = array_map(fn (array $c, string $name) => $c + ['label' => __('map.part.'.$name)], $changes, $names);
            }
        }

        // an order printed by parts: every part, the colour the design names for it, and the spool chosen so far
        $partPlates = $order->partPlates();
        $partSpools = $partPlates ? FarmPrinterSlot::with(['color', 'printer'])->whereIn('id', array_filter(array_column($partPlates, 'slot_id')))->get()->keyBy('id') : collect();
        $parts = array_map(fn ($p, $i) => [
            'part' => $p['part'], 'plate' => $order->onePlate() ? 1 : $i + 1, 'label' => OrderService::partLabel($order->modelFile, (string) $p['part']),
            // the colour the design names for it: a tool's part, or a painted file's colour (color_1…)
            'hex' => ($order->modelFile?->tool_params['part_colors'][$p['part']]['hex'] ?? null) ?: ($order->modelFile ? PaintedColors::partHex($order->modelFile, (string) $p['part']) : null),
            'slot_id' => ($p['slot_id'] ?? null) ?: null, 'color_id' => ($p['color_id'] ?? null) ?: null, 'name' => $partSpools->get($p['slot_id'] ?? 0)?->color?->displayName(), 'slot_code' => $admin ? $partSpools->get($p['slot_id'] ?? 0)?->placeLabel() : null,
            'copies' => (int) ($p['copies'] ?? $order->copies), 'minutes' => $p['minutes'] ?? null, 'grams' => $p['grams'] ?? null,
            // the part's own plate for the preview, in the colour of its spool (the design's colour until one is chosen)
            'spool_hex' => $partSpools->get($p['slot_id'] ?? 0)?->color?->hex,
            'model_url' => $order->absolutePartStlPath($p) && ! $order->hidesModelFrom($request->user()) ? route('farm.orders.part_model', [$order, $p['part']]).'?v='.MeshResponse::version($order->absolutePartStlPath($p)) : null,
        ], $partPlates, array_keys($partPlates));

        return [
            'token' => $order->token,
            'number' => $order->number,
            // the admin's page says where the spools sit; the customer's never names a spool (docs/AL.md §20)
            'admin' => $admin,
            // the kind the order was made with (the calculator's choice): the kind a tile of several kinds opens on
            'material_kind' => $order->color?->isPatterned() ? $order->color->kindLabel() : $order->material?->label(),
            'changes' => $parts ? [] : $changes, 'first_label' => $parts ? null : $firstLabel,
            // the colour the design's first layer (the plate) was made in: the order page's first choice of a set of colours looks at it
            'first_hex' => $parts ? null : (($order->modelFile?->tool_params['part_colors']['body']['hex'] ?? null) ?: ($order->modelFile?->codeColors()[0] ?? null)),
            // a giant statue is printed in one colour (docs/AW.md): its pieces are plates, not parts to colour, so the page
            // offers no colour per part and shows the model as one (Roman, 2 Dec 2026: order 613 offered copper and red)
            'by_parts' => $order->isByParts() && ! $order->isGiant(),
            'parts' => $order->isGiant() ? [] : $parts,
            // the parts print together on one plate, the machine changing spools (so many times) – or one plate each
            'one_plate' => $order->onePlate(),
            'filament_changes' => (int) ($order->slice_result['changes'] ?? 0),
            // the design's colours share a layer: one plate on a machine with a changer, one piece, or nothing (docs/AL.md §10.8)
            'one_plate_required' => $required,
            // a painted 3MF in its colours: one plate too, but its copies share it (the tool's designs go one piece at a time)
            'painted_colors' => $painted,
            // a painted 3MF whether or not it is ordered in its colours: the box then says "print in the painted colours", not "parts"
            'painted_file' => PaintedColors::painted($order->modelFile),
            // … painted by the parts of a generated bust or pet without the tool (ModelPainter::auto): "print in colours"
            'painted_auto' => ! empty($order->modelFile?->tool_params['paint']['auto']),
            // a painted 3MF that could not print in colour: the page offers it in one colour (by parts off, recalculated)
            // "print again" makes a new order from this one (again): from the payment on
            'repeatable' => $order->repeatable(),
            'offer_one_color' => $painted && $order->status === FarmOrder::STATUS_FAILED && ! $order->number && $order->error === 'painted_one_plate',
            // how many separately printed parts the design has: two or more, and the order page offers "print them apart"
            'part_count' => $choosing && $order->modelFile ? count(OrderService::designParts($order->modelFile)) : 0,
            // how many colours one print takes on the machine the order sits on (each machine card says its own)
            'max_colors' => $order->printer?->colorLimit() ?? ColorLimit::farm(),
            'colors_over' => $choosing ? $this->colorsOver($order) : null,
            'status' => $order->status,
            // priced before the slice the order is ready to be ordered, not waiting for anything (docs/AN.md §27)
            'status_text' => $quoting ? __('farm.status.sliced') : $order->statusText(),
            // a big model (docs/AL.md §11): sliced only on the customer's word, the page estimates the price until then
            'big' => (bool) $order->big_model,
            // no slice before the customer's word (farm.slice_on_demand, docs/AN.md §26): a small waiting order shows the
            // choices and one button, and a changed choice makes the price out of date until it is recalculated
            'on_demand' => OrderService::sliceOnDemand(),
            // … and priced from an estimate before that, binding (docs/AN.md §27): the page shows the price at once, a changed
            // choice is priced again without a slice, and the order is paid from here
            'quote' => $quoting,
            // a tool's design, not paid yet: the way back to the tool with this design open ("Upravit tvar a rozměry")
            'tool_url' => $order->paid_at === null && ! $order->designer_model_id && $order->modelFile ? (UploadController::toolOf($order->modelFile)['url'] ?? null) : null,
            // … and its model grouped by piece (ToolsApiController::paramPieces, what the calculation paints by): until the
            // parts are prepared by the first slice, the preview of an order by parts shows the motif in colours with it
            // … a painted file's too: its STL ordered by colour, the ranges named after the parts (PaintedColors::pieces)
            'pieces_url' => $order->paid_at === null && $order->modelFile && ! $order->hidesModelFrom($request->user())
                ? ((UploadController::toolOf($order->modelFile)['pieces_url'] ?? null) ?: (PaintedColors::pieces($order->modelFile) ? route('api.files.pieces', $order->modelFile->uuid) : null)) : null,
            // built face down: the preview shows it turned over, motif up; the print pose itself does not change (§26 C)
            'face_down' => (bool) $order->modelFile?->printsFaceDown(),
            'choosing' => $choosing,
            'slice_minutes' => $order->big_model ? BigModel::minutes($order->slice_estimate_s) : null,
            'slice_run' => (int) $order->slice_run,
            'estimate' => $quoting ? null : $this->estimateFor($order),
            'stage' => $stage = $this->stageOf($order),
            'stage_step' => $stage ? (array_search($stage, self::STAGES, true) ?: 0) + 1 : null,
            'stage_total' => count(self::STAGES),
            'error' => $order->error,
            // a stopped print waits for the operator with the money held: the texts of a failure ("we gave the credit back") would not be true
            'error_text' => $order->error && ! $order->isStopped() ? trim(CardRefunds::errorText($order, $this->errorDataFor($order, $check)).' '.$this->quoteRefundText($order)) : null,
            // the print stopped and the farm's operator decides what next (docs/AL.md §25): the sentence the page says instead of times
            'stopped' => $order->isStopped() ? __('farm.order.stopped_note') : null,
            // money sent back to the card for this order (what the bank has confirmed giving back)
            'refunded' => $order->paid_at ? (app(CardRefunds::class)->refunded($order) ?: null) : null,
            // a model of millions of triangles takes minutes to check and slice (thinned first, docs/AL.md §10.11): said while it works
            'big_model' => ($triangles = (int) ($order->modelFile?->triangles ?? 0)) > (int) config('engines.mesh.decimate_above')
                ? __('farm.order.big_model', ['n' => number_format($triangles / 1e6, 1, app()->getLocale() === 'en' ? '.' : ',', '')]) : null,
            'quality' => $order->quality,
            'strength' => $order->strength,
            'copies' => $order->copies,
            'scale' => (float) ($order->scale ?: 1),
            // a figure with a thin leg or neck: the smallest scale it is printed in (FigureMinSize; null = no limit)
            'min_scale' => FigureMinSize::scale($order->modelFile),
            'raw_bbox' => $order->modelFile?->bbox,
            'slot' => $order->farm_printer_slot_id,
            'printer' => $order->printer ? ['name' => $order->printer->name, 'bed' => (int) $order->printer->bed_x.' × '.(int) $order->printer->bed_y.' × '.(int) $order->printer->bed_z.' mm'] : null,
            'max_copies' => $check['max_copies'] ?? null,
            'plates' => $order->plates,
            'plates_done' => $order->plates_done,
            'giant' => $this->giantOf($order),
            // a series of trophies as one order: its pieces with their lines and colours, how far each is (docs/AX.md §19)
            'series' => $this->seriesOf($order),
            'plate_copies' => $order->plate_copies,
            'plate_layout' => $order->plateLayout(),
            // the copies of one plate of parts in a grid [columns, rows] (docs/AL.md §10.13, §14.8); null for a single piece or a plate per part
            'copies_grid' => $order->onePlate() && is_array($order->slice_params['copies_grid']['grid'] ?? null) ? array_map('intval', $order->slice_params['copies_grid']['grid']) : null,
            'plate_now' => $job && $job->isActive() ? $job->plate : null,
            'piece_dims' => $check['piece_dims'] ?? null,
            'unit' => array_search($order->unit_scale, ModelValidator::UNITS, false) ?: 'mm',
            'unit_guess' => $check['unit_guess'] ?? null,
            'dims' => $check['dims'] ?? null,
            'raw_dims' => $check['raw_dims'] ?? null,
            'warnings' => array_map(fn ($w) => __('farm.warn.'.$w['code'], $w['data'] ?? []), $check['warnings'] ?? []),
            'orientation_changed' => (bool) ($order->orientation['changed'] ?? false),
            'supports' => $order->supports_used,
            'supports_mode' => $order->supports ?: 'auto',
            'settings' => PrintSettings::of($order) ?: null,
            'admin_overrides' => PrintSettings::adminOverrides($order) ?: null,
            'color_change_mm' => $order->colorChangeMm(),
            'second_slot' => $order->second_slot_id,
            'second_color' => $order->second_color_id && $order->secondColor ? ['name' => $order->secondColor->displayName(), 'hex' => $order->secondColor->hex] : null,
            'minutes' => $order->est_minutes,
            'grams' => $order->est_grams,
            'meters' => $order->est_meters,
            'price' => $order->price,
            'total' => $order->price_total,
            'currency' => $currency,
            ...$this->giantState($order),
            // the discount code field of the page (null while the codes are switched off: the page has no field at all)
            'promo' => $this->promoState($order),
            // what delivery is on offer and for how much, while it can still be chosen
            'shipping' => $order->status === FarmOrder::STATUS_SLICED || $quoting ? $this->shipping->offer($order, $currency) : null,
            // a delivery to agree: the contact the operator will use, so the customer sees it is the right one
            'destination' => $order->isParcel() || $order->isLetter() ? $this->destinationText($order)
                : ($order->isIndividual() && $order->paid_at !== null ? __('farm.delivery.individual_contact', ['contact' => implode(', ', array_filter([$order->shipping_address['phone'] ?? null, $order->shipping_address['email'] ?? $order->user?->email]))]) : null),
            'tracking_url' => $order->tracking_url,
            'colors' => $colors,
            // the last card payment made for this order from this page: the page waits for the bank, or says the money stayed as credit
            'card' => ($card = Payment::where('farm_order_id', $order->id)->where('purpose', Payment::PURPOSE_ORDER)->latest('id')->first()) ? ['status' => $card->status, 'result' => $card->context['result'] ?? null] : null,
            'color' => $order->color ? ['name' => $order->color->kindLabel().' '.$order->color->displayName(), ...$order->color->look(), 'hex' => $order->color->hex, 'finish' => $order->color->material->finish, 'code' => $admin ? $order->slot?->placeLabel() : null] : null,
            // every spool of the order as chosen so far: the line under the number; the admin reads where each one sits
            'spools' => array_map(function (array $l) use ($admin): array {
                $l['code'] = $admin ? $l['place'] : null;
                unset($l['place']);

                return $l;
            }, $order->spoolLines()),
            // not paid yet: the delivery the page opens with (the last one used, else the cheapest), so the sum with the
            // delivery is on the page at once; paid: the one chosen
            'delivery' => $order->paid_at !== null ? $order->delivery : $this->preselectedDelivery($order, $request),
            'min_charge' => self::minCharge($currency),
            // a guest's order, or a guest looking at it: no credit (the card pays all of it)
            'balance' => $order->user && $request->user() ? $this->wallet->balance($request->user()->id === $order->user_id ? $request->user() : $order->user)->amount : 0.0,
            'guest' => $request->user() === null || $order->isGuest(),
            'model_url' => ($order->absolutePrintStlPath() || $order->modelFile?->stl_path) && ! $order->hidesModelFrom($request->user()) ? route('farm.orders.model', $order).'?v='.MeshResponse::version($order->absolutePrintStlPath() ?: $order->modelFile?->absoluteStlPath()) : null,
            'supports_url' => $order->absoluteSupportsPath() ? route('farm.orders.supports', $order).'?v='.($order->updated_at?->timestamp ?? 0) : null,
            'queue' => app(Dispatcher::class)->estimate($order, $this->settings),
            // the farm is paused and this order waits for its end (FarmState): the sentence the page says instead of start times
            'pause' => FarmState::holds($order) ? FarmState::holdLine() : null,
            'timelapse_url' => $order->timelapse_path ? route('farm.orders.timelapse', $order) : null,
            // the photo of the finished print on its backdrop (PrintPhotos), once the operator took one
            'photo_url' => $order->photoUrl(),
            'short_url' => $order->timelapse_short_path ? route('farm.orders.short', $order) : null,
            // what stopping a running print would cost right now (the printed share)
            'cancel_keep' => $order->status === FarmOrder::STATUS_PRINTING && $job ? app(OrderFlow::class)->shareOfPrice((array) $order->price, (float) $job->progress / 100) : null,
            'print' => $job ? [
                'status' => $job->status, 'progress' => $job->progress,
                'snapshot_url' => $job->snapshot_path ? route('farm.orders.snapshot', $order).'?t='.($job->snapshot_at?->timestamp ?? 0) : null,
                'snapshot_at' => $job->snapshot_at?->toIso8601String(),
            ] : null,
            'can_cancel' => $order->cancellableByCustomer(),
            'final' => in_array($order->status, [FarmOrder::STATUS_HANDED_OVER, FarmOrder::STATUS_CANCELLED], true),
        ];
    }

    /**
     * A price paid before the slice whose slice then failed (the model could not be prepared): the money went back by
     * itself (OrderFlow::fail gives it back, to the card when it came from one), and the page says so.
     */
    private function quoteRefundText(FarmOrder $order): string
    {
        if ($order->status !== FarmOrder::STATUS_FAILED || $order->paid_at === null || $order->queued_at !== null || ! isset($order->price['quote'])) {
            return '';
        }

        return __(app(CardRefunds::class)->goesToCard($order) ? 'farm.order.quote_failed_card' : 'farm.order.quote_failed_credit');
    }

    /**
     * What the page needs to estimate the price of a big model before it is sliced, the way the calculator's first page
     * does (resources/js/calc/rough.ts, the same constants as App\Domain\Calculation\RoughEstimator) and the way the farm
     * prices (PriceCalculator): the model's volume and surface, the rough constants, the farm's fees in crowns, the
     * designer's reward, and the rate for an account in euros. The kind's price per gram and density and the machine's
     * rates ride with every colour (`colors[].rates`). Null once the order is paid or for a small model.
     */
    private function estimateFor(FarmOrder $order): ?array
    {
        $file = $order->modelFile;
        if (! $order->big_model || $order->paid_at !== null || ! $file || $file->volume_mm3 === null) {
            return null;
        }
        $card = $order->designer_model_id ? $order->designerModel : null;

        // the overhang share the first page measured in the browser (ShapeRange, docs/M.md §6): the range here follows it too
        $rough = Calculation::query()->where('model_file_id', $file->id)->whereNotNull('rough')->latest('id')->value('rough');
        $overhang = is_array($rough) && isset($rough['shape']['overhang_share']) && is_numeric($rough['shape']['overhang_share']) ? (float) $rough['shape']['overhang_share'] : null;

        return [
            'volume_mm3' => (float) $file->volume_mm3,
            'area_mm2' => $file->area_mm2 !== null ? (float) $file->area_mm2 : null,
            'overhang_share' => $overhang,
            // the mesh's triangles raise the lower bound of the range (ShapeRange, docs/M.md §6.6); measured, or read off a binary STL's header
            'triangles' => Threshold::triangles($file) ?: null,
            'rough' => Arr::only((array) config('pricing.rough'), ['perimeters', 'line_width_mm', 'shell_fraction_fallback', 'support_factor', 'minutes_per_gram', 'overhead_minutes', 'quality_time_factor', 'quality_layer_mm', 'range']),
            'strengths' => array_map(fn ($s) => (int) ($s['infill'] ?? 15), (array) $this->settings->get('strengths')),
            'rates' => ['fixed_fee' => (float) $this->settings->get('fixed_fee'), 'min_price' => (float) $this->settings->get('min_price'), 'vat_percent' => $this->shipping->vatPercent('CZ'), 'rounding' => (float) $this->settings->get('rounding')],
            'royalty_czk' => $card && $card->profile?->user_id !== $order->user_id ? (float) $card->royalty_czk : 0.0,
            'royalty_cap' => (float) config('catalog.royalty_cap', 0.30),
            'eur_rate' => Money::rate(),
        ];
    }

    /**
     * The delivery an unpaid order's page opens with, so the line of the delivery and the sum with it are there at once
     * (the sales path, 25 Oct 2026): the way the customer's last paid order went when it is still on offer, else the
     * cheapest way to the country of the profile (pickup when the farm offers it, else the kind of parcel that costs
     * less). The customer changes it on the page; the price of a parcel is asked for as before (quote).
     */
    private function preselectedDelivery(FarmOrder $order, Request $request): string
    {
        $modes = $this->shipping->modes($order);
        $last = $order->user_id === null ? null : FarmOrder::where('user_id', $order->user_id)->whereNotNull('paid_at')->where('id', '!=', $order->id)->latest('paid_at')->value('delivery');
        // a delivery agreed by hand is an exception the customer picks every time, never the page's first choice
        if ($last && $last !== Shipping::INDIVIDUAL && in_array($last, $modes, true) && ($last !== Shipping::LETTER || $this->shipping->letterFits($order))) {
            return (string) $last;
        }
        if (in_array(Shipping::PICKUP, $modes, true)) {
            return Shipping::PICKUP;
        }
        $owner = $order->user;
        $country = strtoupper((string) ($owner?->country ?: 'CZ'));
        $currency = $this->currencyFor($order, $request);
        $grams = $this->shipping->parcelGrams($order);
        $prices = [];
        foreach ([Shipping::POINT, Shipping::HOME, Shipping::LETTER] as $mode) {
            if (in_array($mode, $modes, true) && ($mode !== Shipping::LETTER || $this->shipping->letterFits($order)) && ($p = $this->shipping->price($mode, $country, $grams, $currency)) !== null) {
                $prices[$mode] = $p->amount;
            }
        }
        asort($prices);

        return (string) (array_key_first($prices) ?? (array_values(array_diff($modes, [Shipping::INDIVIDUAL, Shipping::LETTER]))[0] ?? $modes[0] ?? Shipping::POINT));
    }

    /** "Z-BOX Praha 9, Českomoravská 12" or "Roman Vzor, Dlouhá 1, 301 00 Plzeň, Česko": where the parcel goes, for the paid order. */
    private function destinationText(FarmOrder $order): string
    {
        $to = (array) $order->shipping_address;
        $country = Countries::name($to['country'] ?? null);
        if ($order->isLetter()) {
            $where = implode(', ', array_filter([(string) ($to['name'] ?? ''), (string) ($to['street'] ?? ''), trim(($to['zip'] ?? '').' '.($to['city'] ?? ''))]));

            return $order->shipped_at
                ? __('farm.delivery.letter_sent', ['where' => $where, 'date' => $order->shipped_at->timezone(config('app.timezone'))->format('j. n. Y')])
                : __('farm.delivery.letter_to', ['where' => $where]);
        }

        return $order->delivery === Shipping::POINT
            ? implode(', ', array_filter([(string) ($to['pickup_point_name'] ?? ''), $country]))
            : implode(', ', array_filter([(string) ($to['name'] ?? ''), (string) ($to['street'] ?? ''), trim(($to['zip'] ?? '').' '.($to['city'] ?? '')), $country]));
    }

    /** The data of the order's error, a part named in it under the name its tool shows. */
    private function errorDataFor(FarmOrder $order, array $check): array
    {
        $data = $this->errorData($check, (string) $order->error);
        if ($order->error === 'painted_one_plate') {
            // why the colours could not go on one plate: the slicer's own words stay in the order's record
            $why = 'farm.painted_reason.'.$order->error_detail;
            $data['reason'] = __(Lang::has($why) ? $why : 'farm.painted_reason.other');
        }
        if (isset($data['part'])) {
            $data['part'] = OrderService::partLabel($order->modelFile, (string) $data['part']);
        }

        return $data;
    }

    private function errorData(array $check, string $code): array
    {
        foreach ($check['errors'] ?? [] as $e) {
            if ($e['code'] === $code) {
                return (array) $e['data'];
            }
        }

        return [];
    }

    /**
     * Who may see and act on the order: its account, an admin, the anonymous session that made it (a guest, also after
     * the payment gave it an account), and whoever opened the signed link of the guest's mail in this browser.
     */
    private function authorizeOrder(Request $request, FarmOrder $order): void
    {
        $user = $request->user();
        if ($user && ($order->user_id === $user->id || $user->isAdmin())) {
            return;
        }
        $session = $this->session($request);
        if ($order->anonymous_session_id !== null && $session?->id === $order->anonymous_session_id) {
            return;
        }
        // the link of the confirmation mail works without signing in; the page's later requests ride on the session
        $seen = (array) ($request->hasSession() ? $request->session()->get('farm.orders', []) : []);
        if ($request->hasValidSignature() && $request->hasSession()) {
            $request->session()->put('farm.orders', array_values(array_unique([...$seen, $order->token])));

            return;
        }
        abort_unless(in_array($order->token, $seen, true), 404);
    }

    /** The visitor's anonymous session (cookie mp_sid), saved: a robot's unsaved one owns nothing. */
    private function session(Request $request): ?AnonymousSession
    {
        $session = $request->attributes->get('anon_session');

        return $session instanceof AnonymousSession && $session->exists ? $session : null;
    }

    /**
     * A guest: so many orders from one address an hour (a robot clearing its cookie gets a new session, not a new
     * address). The refusal's text, or null when this order may be made (and is counted).
     */
    private function guestLimit(Request $request): ?string
    {
        if ($request->user()) {
            return null;
        }
        $key = 'farm-guest-order:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('farm.guest.orders_per_hour_ip', 10)))) {
            return __('farm.refuse.guest_limit', ['minutes' => (int) ceil(RateLimiter::availableIn($key) / 60)]);
        }
        RateLimiter::hit($key, 3600);

        return null;
    }

    /** A guest while the farm is not offered to guests (`farm.public` off): the login first, as before. */
    private function guestBlocked(Request $request): ?RedirectResponse
    {
        return $request->user() || FarmGate::offered() ? null : redirect()->guest(route('login'));
    }

    /**
     * A file uploaded before logging in belongs to the anonymous session: an account takes it over, a guest orders it
     * from that session (the payment's account takes it over later, GuestCheckout); somebody else's file is refused.
     */
    /** Whether the visitor already holds this file: their account's, or their anonymous session's. */
    private function ownsFile(Request $request, ModelFile $file): bool
    {
        if ($file->owner_user_id !== null) {
            $user = $request->user();

            return $user !== null && ($file->owner_user_id === $user->id || $user->isAdmin());
        }
        $session = $this->session($request);

        return $session !== null && $file->anonymous_session_id === $session->id;
    }

    private function claim(Request $request, ModelFile $file): void
    {
        $user = $request->user();
        if ($file->owner_user_id === null) {
            $session = $this->session($request);
            abort_unless($session && $file->anonymous_session_id === $session->id, 403);
            if ($user) {
                $file->forceFill(['owner_user_id' => $user->id])->save();
            }

            return;
        }
        abort_unless($user && ($file->owner_user_id === $user->id || $user->isAdmin()), 403);
    }
}
