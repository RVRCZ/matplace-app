<?php

namespace App\Domain\Farm;

use App\Domain\Affiliate\Affiliates;
use App\Domain\Affiliate\Coupons;
use App\Domain\Files\PaintedColors;
use App\Domain\Generation\SourcePhotos;
use App\Domain\Tools\ArtGenerator;
use App\Domain\Tools\GiantInquiries;
use App\Domain\Tools\GiantStatue;
use App\Domain\Tools\MapBuilder;
use App\Domain\Tools\MapColours;
use App\Domain\Tools\MapVillage;
use App\Domain\Tools\ModelEditor;
use App\Domain\Tools\ParametricGenerator;
use App\Engines\DTO\Dimensions;
use App\Engines\Mesh\StlFile;
use App\Jobs\PrepareFarmOrder;
use App\Models\AnonymousSession;
use App\Models\Calculation;
use App\Models\CatalogModel;
use App\Models\DesignerModel;
use App\Models\FarmColor;
use App\Models\FarmMaterial;
use App\Models\FarmOrder;
use App\Models\FarmPrinter;
use App\Models\FarmPrinterSlot;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\Currency;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Everything the customer can do with a farm order before it is paid: create, change presets, see colours and price. */
final class OrderService
{
    public function __construct(private readonly FarmSettings $settings, private readonly PriceCalculator $prices, private readonly Shipping $shipping, private readonly Coupons $coupons, private readonly StatuePrice $statues, private readonly PreSliceQuote $quotes, private readonly CharmPrice $charms, private readonly TrophySeriesPrice $seriesPrices) {}

    /**
     * Nothing is sliced before the customer asks for the price (`farm.slice_on_demand`, docs/AN.md §26): the order is
     * made `awaiting_choices`, its page shows the choices and one button. A big model (BigModel: millions of triangles,
     * or a calculation that took over a minute to slice) always waited so (docs/AL.md §11) and still shows a rough price
     * meanwhile; `big_model` keeps that meaning and is never set for a small one. With the switch off a small model is
     * sliced at once, as before. `$calculation` is the one the order comes from, when it comes from the calculator: its
     * slice time is part of the verdict and of the minutes the page promises.
     *
     * `$sliceNow`: a print made again (the choices are those of an order already sliced and paid): sliced at once.
     * `$replace`: the visitor's own waiting order of an earlier design of the same tool, never sliced: the new design
     * takes its place instead of another order being made (OrderController::replaceable).
     *
     * A guest (no `$user`) orders under the anonymous session `$session`; the card payment gives the order an account
     * (App\Domain\Farm\GuestCheckout, docs/AO.md).
     *
     * @throws FarmRefusal with a code the UI translates: not_ready, too_big, daily_limit, no_printer
     */
    public function create(?User $user, ModelFile $file, string $quality = 'standard', string $strength = 'standard', ?string $unit = null, int $copies = 1, float $scale = 1.0, ?int $colorId = null, string $supports = 'auto', ?int $secondColorId = null, ?DesignerModel $card = null, ?CatalogModel $inspiration = null, ?array $changeColorIds = null, ?array $partColorIds = null, ?string $materialCode = null, ?Calculation $calculation = null, ?AnonymousSession $session = null, array $carry = [], bool $sliceNow = false, ?FarmOrder $replace = null): FarmOrder
    {
        $scale = max(0.25, min((float) config('pricing.max_scale', 4), $scale));
        // a giant statue (the file of the cut of /tools/giant) is one statue: no copies, no resizing, the pieces are its parts;
        // a map composed of tiles (MapVillage) is ordered the same way: one order, its tiles the parts
        $giant = self::inPieces($file);
        // a map of a place from measurements prints with 10 % infill and no supports (docs/W.md section 12)
        if (MapBuilder::isMeasured($file)) {
            ['strength' => $strength, 'supports' => $supports] = MapBuilder::PRINT;
        }
        if ($giant && ($copies > 1 || abs($scale - 1.0) > 0.0001)) {
            throw new FarmRefusal('giant_one');
        }
        if (! FarmGate::open($user)) {
            throw new FarmRefusal('closed');   // an admin orders on a closed farm; a customer waits
        }
        // whatever came in (STL, 3MF, STEP, OBJ…), the upload pipeline normalised it to an STL; only a file that failed
        // that or is still being processed cannot be printed
        if ($file->error === 'too_many_triangles') {
            throw new FarmRefusal('too_many_triangles', ['max' => number_format((int) config('engines.mesh.max_triangles') / 1e6, 0)]);
        }
        if (! $file->isReady()) {
            throw new FarmRefusal('not_ready');
        }
        $maxMb = (int) $this->settings->get('max_upload_mb');
        if ($file->size_bytes > $maxMb * 1024 * 1024) {
            throw new FarmRefusal('too_big', ['max' => $maxMb]);
        }
        if (! $user && ! $session?->id) {
            throw new FarmRefusal('closed');   // nobody to own the order (a robot's unsaved session)
        }
        if (! $replace && empty($carry['series'])) {
            $this->assertDailyLimit($user ?? $session);   // the order replaced was counted when it was made; a trophy series is one request (docs/AX.md)
        }

        // the kind the order is sliced and first priced for: the cheapest one really loaded in a printer whose plate
        // takes the model; the price is recomputed for the kind and machine of the colour the customer picks
        $largest = $this->printers()->sortByDesc(fn (FarmPrinter $p) => $p->bedVolume())->first();
        if (! $largest) {
            throw new FarmRefusal('no_printer');
        }
        // numbers that cannot be millimetres (0.12 = metres, 1.5 = inches): start from the likely unit, the customer can change it
        $raw = is_array($file->bbox) ? Dimensions::fromArray($file->bbox) : null;
        if ($unit === null && $raw && ! $giant) {
            $guess = ModelValidator::guessUnit($raw, new Dimensions($largest->bed_x, $largest->bed_y, $largest->bed_z));
            $unit = $guess['confident'] ? $guess['unit'] : null;
        }
        // what a machine has to take: the whole model, or its largest piece for a giant statue (the file lays all of them out)
        $dims = $giant ? ($file->largestPartDims() ?? $raw) : $raw?->scaled((ModelValidator::UNITS[$unit] ?? 1.0) * $scale);
        $quality = $this->knownQuality($quality);
        // the model may fit no plate at all: start on the biggest machine that takes this quality and let the check say so
        $fallback = $this->printers()->filter(fn (FarmPrinter $p) => $p->takesQuality($quality))->sortByDesc(fn (FarmPrinter $p) => $p->bedVolume())->first();
        [$printer, $material] = $this->printerAndMaterialFor($dims, $quality, $materialCode) ?? [$fallback, $fallback ? $this->loadedMaterials($fallback)->first() : null];
        // the customer already chose a colour: the order goes to the machine that holds that spool and takes the model
        $chosen = $colorId ? $this->offeredColors($quality)->first(fn ($r) => $r['color']->id === $colorId && ($dims === null || $r['printer']->fits($dims))) : null;
        if ($chosen) {
            [$printer, $material] = [$chosen['printer'], $chosen['color']->material];
        }
        if (! $printer || ! $material) {
            throw new FarmRefusal('no_printer');
        }
        // the parts in colours of their own: the machine that holds the first colour and every one of them (the customer
        // picks colours, the farm the machine); when none holds them all, the first colour's machine prints the parts it
        // cannot colour in the first colour (spoolsForParts)
        // a file that prints in colour on a tool changer alone (a map in its colours): the first colour's spool on a tool
        // changer when one holds it (else the order says why and offers one colour, PrepareFarmOrder)
        if ($chosen && $partColorIds !== null && $file->toolChangerOnly() && ! $chosen['printer']->isToolChanger()
            && ($tc = $this->firstsAcross($chosen['slot'], null, $quality)->first(fn (FarmPrinterSlot $s) => $s->printer->isToolChanger() && ($dims === null || $s->printer->fits($dims))))) {
            $chosen = ['slot' => $tc, 'color' => $tc->color, 'printer' => $tc->printer];
            [$printer, $material] = [$chosen['printer'], $chosen['color']->material];
        }
        if ($chosen && $partColorIds && ($first = $this->machineForColors($chosen['slot'], array_values($partColorIds), null, $quality, $file->toolChangerOnly()))
            && $first->id !== $chosen['slot']->id && ($dims === null || $first->printer->fits($dims))) {
            $chosen = ['slot' => $first, 'color' => $first->color, 'printer' => $first->printer];
            [$printer, $material] = [$chosen['printer'], $chosen['color']->material];
        }
        // the colours of a plate with a text or of a picture in filament colours, chosen on the start page: spools of the
        // same machine, one per change of the design (an older caller names just the one second colour)
        $picked = $chosen ? $this->spoolsForChanges($chosen['slot'], $file->colorChanges((ModelValidator::UNITS[$unit] ?? 1.0) * $scale), $changeColorIds ?? ($secondColorId ? [$secondColorId] : [])) : [];
        $second = $picked && $picked[0]['slot_id'] !== $chosen['slot']->id ? FarmPrinterSlot::with('color')->find($picked[0]['slot_id']) : null;
        // the parts of the design printed separately, each from its own spool: one plate per part, laid out when it is prepared
        $partPlates = $giant ? $this->giantPlates($file, $chosen['slot'] ?? null, $printer, $material, $quality)
            : ($partColorIds !== null ? $this->spoolsForParts($chosen['slot'] ?? null, self::designParts($file), $partColorIds) : []);
        // a big model is not sliced before the customer has chosen: the order waits for the button on its page
        $big = BigModel::judge($file, $calculation, max(1, min(PlateLayout::MAX_COPIES, $copies)));
        // … and with the switch on no order is: the slice starts on the customer's word (the button of the order page)
        // a series of trophies is never sliced itself: its pieces are, once it is paid (TrophySeriesPrints)
        $series = is_array($carry['series_order'] ?? null) && $carry['series_order'] !== [] ? $carry['series_order'] : null;
        $wait = $big['big'] || (self::sliceOnDemand() && ! $sliceNow) || $series !== null;
        $from = $replace?->status;

        // the order and its first event together: one that cannot write its history is not made at all (orders 218–221,
        // 25 Oct 2026: the event column was too narrow for the new state and the orders stayed without a history)
        $order = DB::transaction(fn () => tap(($replace ?? new FarmOrder(['token' => Str::random(32)]))->forceFill(array_merge([
            'user_id' => $user?->id,
            'anonymous_session_id' => $user ? null : $session->id,
            'model_file_id' => $file->id,
            'status' => $wait ? FarmOrder::STATUS_AWAITING_CHOICES : FarmOrder::STATUS_UPLOADED,
            'stage' => $wait ? null : 'checking',
            'big_model' => $big['big'],
            'slice_estimate_s' => $big['big'] ? $big['estimate_s'] : null,
            'quality' => $this->knownQuality($quality),
            'strength' => $this->knownStrength($strength),
            'supports' => $supports === 'off' ? 'off' : 'auto',
            'copies' => $giant ? 1 : max(1, min(PlateLayout::MAX_COPIES, $copies)),
            // a giant statue knows its plates from the start (one per piece); every other order gets them from the slice, as before
            'plates' => $giant ? max(1, count($partPlates)) : ($replace?->plates ?? 1),
            'unit_scale' => ModelValidator::UNITS[$unit] ?? 1.0,
            'scale' => round($scale, 3),
            'farm_material_id' => $material->id,
            'farm_printer_id' => $printer->id,
            'farm_color_id' => $chosen['color']->id ?? null,
            'farm_printer_slot_id' => $chosen['slot']->id ?? null,
            'second_slot_id' => $second?->id,
            'second_color_id' => $second?->color->id,
            'color_changes' => $partPlates ? null : ($picked ?: null),
            'giant' => $giant,
            // a series of trophies (docs/AX.md §19): its pieces, their lines and colours; null for every other order
            'series' => $series,
            'by_parts' => $partPlates !== [],
            'part_plates' => $partPlates ?: null,
            // the account's currency, or the one this customer sees prices in until the first payment fixes it
            'currency' => $user?->currency ?: Currency::current($user),
            // a designer's card (the reward is added to the price) or the inspiration page the customer came from
            'designer_model_id' => $card?->id,
            'catalog_model_id' => $inspiration?->id,
            'note' => $inspiration?->attribution(),
            // a repeated print (docs/AL.md §15): the advanced numbers and the note of the order it repeats
        ], array_intersect_key($carry, array_flip(['print_settings', 'note'])))), function (FarmOrder $order) use ($user, $big, $wait, $from, $replace, $file) {
            if ($replace) {
                $order->created_at = now();   // made anew with the new design: the week the prune gives a waiting order starts again
            }
            $order->save();
            $order->events()->create(['from' => $from, 'to' => $order->status, 'actor' => 'user', 'actor_id' => $user?->id,
                'note' => $replace ? 'design changed in the tool: file '.$file->uuid.' takes the place of the one this order waited with'
                    : ($big['big'] ? 'big model ('.($big['reason'] === 'slice_time' ? 'calculation sliced in '.round((float) $big['slice_s']).' s' : number_format($big['triangles'] / 1e6, 1, '.', '').' M triangles').'): the slice waits for the choices'
                        : ($wait ? 'the slice waits for the word of the customer' : null))]);
        }));
        // a bust or a pet from a photo: the front photo is kept with the order for its videos (SourcePhotos)
        app(SourcePhotos::class)->keep($order, $file);
        // the partner whose link brought the customer (docs/AT.md); never lets an order down
        Affiliates::safely(fn () => app(Affiliates::class)->attributeNew($order), 'attribution');
        // after the commit: a worker that picks the job up before the row is there would find no order and give up
        if (! $wait) {
            PrepareFarmOrder::dispatch($order->id);
        }

        // the price before the slice (docs/AN.md §27): the waiting order carries its estimate and price from the start
        return $this->applyQuote($order);
    }

    /**
     * A file ordered as ONE order whose parts are printed as orders of their own (GiantPrints: parts = child orders): the cut
     * of a giant statue, and a map composed of tiles.
     */
    public static function inPieces(?ModelFile $file): bool
    {
        return GiantStatue::isGiantFile($file) || MapVillage::isCompositionFile($file);
    }

    /** No order is sliced before its customer asks for the price (config farm.slice_on_demand, docs/AN.md §26). */
    public static function sliceOnDemand(): bool
    {
        return (bool) config('farm.slice_on_demand', true);
    }

    /**
     * The price is known before the slice and binding (config farm.quote_before_slice, docs/AN.md §27): the waiting
     * order is priced from an estimate, paid from there and sliced after the payment. Only where orders wait for the
     * customer's word at all.
     */
    public static function quoteBeforeSlice(): bool
    {
        return self::sliceOnDemand() && (bool) config('farm.quote_before_slice', true);
    }

    /**
     * This order is priced from the estimate: a print waiting for the choices, not paid, the switch on, and a model that
     * could be printed on one plate at all (FarmOrder::quotable; anything else waits for the slice as before the quote).
     */
    public static function quoting(FarmOrder $order): bool
    {
        // a series of trophies has its fixed price per piece and is never sliced itself: it is always paid from its waiting state
        if ($order->isSeries()) {
            return $order->awaitsChoices() && $order->paid_at === null;
        }

        return self::quoteBeforeSlice() && $order->awaitsChoices() && $order->paid_at === null && $order->kind === FarmOrder::KIND_PRINT && $order->quotable();
    }

    /**
     * What the order would cost on this machine and kind before any slice: priceFor over the estimated minutes and grams
     * (PreSliceQuote), so a statue's tier, a discount code, the designer's reward and the parcel apply as to every price.
     * Computed on a copy: the page prices every colour's machine without touching the order.
     *
     * @return array<string,mixed> price breakdown with `quote` (minutes, grams, inputs)
     */
    public function quoteFor(FarmOrder $order, FarmPrinter $printer, ?string $delivery = null, ?FarmMaterial $material = null, ?string $country = null, ?string $currency = null): array
    {
        $copy = clone $order;
        $quote = $this->estimateInto($copy, $printer, $material ?? $order->material);

        return $this->priceFor($copy, $printer, $delivery, $material, $country, $currency) + ['quote' => $quote];
    }

    /**
     * The binding price a waiting order of this file would show at once (docs/AN.md §27), for a page that names it before
     * the order exists (the part's page: "Objednat za X Kč", docs/AV.md). The machine, the kind and the defaults are those
     * create() would take, the price is quoteFor's, computed on an order that is never saved; in crowns, the page shows it
     * in the visitor's currency as it shows every price. Null when the farm does not price before the slice, takes no order
     * from this visitor, or has no machine for the file: the page then keeps its range from the estimate.
     *
     * @return array{total: float, currency: string, minutes: int, grams: float, material: string, printer: string}|null
     */
    public function quoteForFile(ModelFile $file, ?User $user, ?AnonymousSession $session, int $copies = 1, ?string $materialCode = null, bool $colours = false): ?array
    {
        // `$colours`: a file that prints in colour on a tool changer alone (a map in its colours), priced in its colours on that
        // machine as its order page prices it (the calculation shows the same number, CalculationController::colorPrices)
        $colours = $colours && $file->toolChangerOnly();
        if (! self::quoteBeforeSlice() || ! $file->isReady() || ! FarmGate::open($user) || (! $user && ! $session?->id)) {
            return null;
        }
        $largest = $this->printers()->sortByDesc(fn (FarmPrinter $p) => $p->bedVolume())->first();
        if (! $largest) {
            return null;
        }
        $giant = self::inPieces($file);
        $mapPrint = MapBuilder::isMeasured($file) ? MapBuilder::PRINT : ['strength' => 'standard', 'supports' => 'auto'];
        $raw = $giant ? ($file->largestPartDims() ?? (is_array($file->bbox) ? Dimensions::fromArray($file->bbox) : null)) : (is_array($file->bbox) ? Dimensions::fromArray($file->bbox) : null);
        $unit = null;
        if ($raw && ! $giant) {
            $guess = ModelValidator::guessUnit($raw, new Dimensions($largest->bed_x, $largest->bed_y, $largest->bed_z));
            $unit = $guess['confident'] ? $guess['unit'] : null;
        }
        // a model nobody could print on one plate gets no price before the slice: the page keeps its range (the pieces of a
        // giant statue are printed one by one: the cut is what makes it printable)
        if (! $giant && ! PreSliceQuote::printable($raw?->scaled(ModelValidator::UNITS[$unit] ?? 1.0), (float) $file->volume_mm3 * (ModelValidator::UNITS[$unit] ?? 1.0) ** 3)) {
            return null;
        }
        $quality = $this->knownQuality('standard');
        $fallback = $this->printers()->filter(fn (FarmPrinter $p) => $p->takesQuality($quality))->sortByDesc(fn (FarmPrinter $p) => $p->bedVolume())->first();
        [$printer, $material] = $this->printerAndMaterialFor($raw?->scaled(ModelValidator::UNITS[$unit] ?? 1.0), $quality, $materialCode)
            ?? [$fallback, $fallback ? $this->loadedMaterials($fallback)->first() : null];
        if ($colours) {
            $printer = $this->printers()->first(fn (FarmPrinter $p) => $p->isToolChanger() && $p->changesSpools() && $p->takesQuality($quality));
            $loaded = $printer ? $this->loadedMaterials($printer) : collect();
            $material = $printer ? ($loaded->first(fn (FarmMaterial $m) => $materialCode !== null && $m->code === $materialCode) ?? $loaded->first()) : null;
        }
        if (! $printer || ! $material) {
            return null;
        }
        $order = (new FarmOrder)->forceFill([
            'user_id' => $user?->id, 'anonymous_session_id' => $user ? null : $session?->id, 'model_file_id' => $file->id,
            'status' => FarmOrder::STATUS_AWAITING_CHOICES, 'kind' => FarmOrder::KIND_PRINT, 'giant' => $giant,
            'quality' => $quality, 'strength' => $this->knownStrength($mapPrint['strength']), 'supports' => $mapPrint['supports'],
            'copies' => max(1, min(PlateLayout::MAX_COPIES, $copies)), 'unit_scale' => ModelValidator::UNITS[$unit] ?? 1.0, 'scale' => 1.0,
            'farm_material_id' => $material->id, 'farm_printer_id' => $printer->id, 'delivery' => Shipping::PICKUP, 'currency' => Money::CZK,
            'by_parts' => $colours,
        ]);
        $order->setRelation('modelFile', $file);
        $order->setRelation('material', $material);
        $order->setRelation('printer', $printer);
        $price = $this->quoteFor($order, $printer, Shipping::PICKUP, $material, null, Money::CZK);

        return ['total' => (float) $price['total'], 'currency' => Money::CZK, 'minutes' => (int) $price['quote']['minutes'], 'grams' => (float) $price['quote']['grams'],
            'material' => (string) $material->code, 'printer' => (string) $printer->key, 'series' => $price['series'] ?? null] + ($giant ? ['giant' => $price['giant'] ?? null, 'parts' => $price['quote']['inputs']['parts'] ?? []] : []);
    }

    /**
     * The estimate for this machine and kind written into the order's minutes and grams (not saved): the checks that
     * read them (enough filament, the parcel's weight) and priceFor then work as after a slice.
     *
     * @return array{minutes: int, grams: float, inputs: array<string, mixed>}
     */
    public function estimateInto(FarmOrder $order, FarmPrinter $printer, FarmMaterial $material): array
    {
        $quote = $this->quotes->estimate($order, $printer, $material);
        if ($order->isSeries()) {
            // the file of a series is its first piece: all its pieces are that figure on the same base (their names change a gram or two)
            $n = max(1, TrophySeriesPrice::count($order));
            $quote['minutes'] = (int) $quote['minutes'] * $n;
            $quote['grams'] = round((float) $quote['grams'] * $n, 1);
        }
        $order->forceFill(['est_minutes' => $quote['minutes'], 'est_grams' => $quote['grams']]);
        if ($order->isGiant() && $order->part_plates) {
            // the pieces carry their own minutes and grams: the price follows their sums (priceFor), whatever machine and kind
            $rows = collect((array) ($quote['inputs']['parts'] ?? []))->keyBy('part');
            $order->forceFill(['part_plates' => array_map(fn ($plate) => isset($rows[$plate['part'] ?? '']) ? array_merge($plate, array_intersect_key($rows[$plate['part']], array_flip(['minutes', 'grams', 'dims']))) : $plate, (array) $order->part_plates)]);
        }

        return $quote;
    }

    /** A waiting order's numbers follow its choices: the estimate and its price on the order's own machine and kind, saved. */
    public function applyQuote(FarmOrder $order): FarmOrder
    {
        if (! self::quoting($order) || ! $order->printer || ! $order->material) {
            return $order;
        }
        $quote = $this->estimateInto($order, $order->printer, $order->material);
        $price = $this->priceFor($order, $order->printer, Shipping::PICKUP, null, null, (string) $order->currency) + ['quote' => $quote];
        $order->forceFill(['price' => $price, 'price_total' => $price['total']])->save();

        return $order;
    }

    /**
     * Another quality, strength or unit: slice again (counts towards the daily limit, like a new order). The same
     * call is the first slice of a big model waiting for the choices (`awaiting_choices` → the button on the page;
     * the order was counted when it was made) and, while a big model is being sliced, a change of the choices: the
     * running slice is overtaken (`slice_run` moves on, PrepareFarmOrder throws a stale result away) and a new one
     * starts with the new choices (docs/AL.md §11).
     *
     * @param  array<string, mixed>|null  $settings  the "advanced" numbers (PrintSettings::FIELDS); null = leave as they are, [] = back to the presets
     * @param  bool|null  $byParts  print the parts of the design separately (each from its own spool) or together; null = leave as it is
     */
    public function reslice(FarmOrder $order, string $quality, string $strength, ?string $unit, ?int $copies = null, ?float $scale = null, ?string $supports = null, ?int $slotId = null, ?array $settings = null, ?bool $byParts = null, ?array $partSlotIds = null): FarmOrder
    {
        // a series of trophies is never sliced itself: its pieces are, with their own settings (TrophySeriesPrints)
        if ($order->isSeries()) {
            throw new FarmRefusal('locked');
        }
        $first = $order->awaitsChoices();
        $restart = $order->sliceRestartable();
        if ((! in_array($order->status, [FarmOrder::STATUS_SLICED, FarmOrder::STATUS_FAILED], true) && ! $first && ! $restart) || $order->paid_at !== null) {
            throw new FarmRefusal('locked');
        }
        // a giant statue is one statue, cut for its size and printed by its pieces (docs/AW.md): its parts, copies, size and unit
        // are no choices of the order page – more copies or another size are refused, the parts stay as the cut made them
        if ($order->isGiant()) {
            if (($copies !== null && $copies > 1) || ($scale !== null && abs($scale - 1.0) > 0.0001) || ($unit !== null && $unit !== 'mm')) {
                throw new FarmRefusal('giant_one');
            }
            $byParts = null;
        }
        // a map from measurements prints one way (MapBuilder::PRINT, docs/W.md section 12): whatever the page sends, its strength
        // and supports stay, and no infill of the advanced numbers gets past them
        if (MapBuilder::isMeasured($order->modelFile)) {
            ['strength' => $strength, 'supports' => $supports] = MapBuilder::PRINT;
            if ($settings !== null) {
                unset($settings['infill']);
            }
        }
        // priced before the slice (docs/AN.md §27): the choices are only kept and priced again, nothing is sliced, so
        // neither the closed farm nor the daily limit has a say here (the payment asks the farm)
        $quoting = self::quoting($order);
        if ($first && ! $quoting && ! FarmGate::open($order->user)) {
            throw new FarmRefusal('closed');   // the farm closed while the order waited; an admin goes on
        }
        if (! $quoting) {
            $this->assertDailyLimit($order->user ?? $order->anonymousSession);
        }
        $from = $order->status;
        $quality = $this->knownQuality($quality);
        if (! $quoting) {
            $order->fill([
                'status' => FarmOrder::STATUS_UPLOADED, 'stage' => 'checking', 'error' => null, 'error_detail' => null,
                'slice_run' => (int) $order->slice_run + 1,
            ]);
        }
        $order->fill([
            'quality' => $quality, 'strength' => $this->knownStrength($strength),
            'supports' => $supports === null ? $order->supports : ($supports === 'off' ? 'off' : 'auto'),
            'copies' => $copies === null ? $order->copies : max(1, min(PlateLayout::MAX_COPIES, $copies)),
            'scale' => $scale === null ? $order->scale : round(max(0.25, min((float) config('pricing.max_scale', 4), $scale)), 3),
            'unit_scale' => ModelValidator::UNITS[$unit] ?? $order->unit_scale,
            'print_settings' => $settings === null ? $order->print_settings : PrintSettings::clean($settings),
            'price' => null, 'price_total' => null,
        ]);
        // another colour: the order moves to the machine that holds that spool and is sliced and priced for it
        // the spool may be another machine's of the same colour (the page names the machine's own slot, docs/AL.md §20):
        // every slot machine by machine, not the one-per-colour list
        $chosen = $slotId ? $this->availableSlots($order)->first(fn ($r) => $r['slot']->id === $slotId) : null;
        if ($chosen) {
            $order->fill([
                'farm_printer_id' => $chosen['printer']->id, 'farm_material_id' => $chosen['color']->material->id,
                'farm_color_id' => $chosen['color']->id, 'farm_printer_slot_id' => $chosen['slot']->id,
            ]);
            $order->unsetRelation('printer')->unsetRelation('material')->unsetRelation('color');
        }
        // the parts of the design printed separately or together (chosen on the order page since the start page has no
        // colours): a plate per part, every part on the first colour until the customer picks its spool
        $parts = $byParts !== null && $byParts !== $order->isByParts() ? self::designParts($order->modelFile) : [];
        if (count($parts) >= 2) {
            $main = $byParts ? $order->slot()->first() : null;
            $order->fill(['by_parts' => $byParts, 'part_plates' => $byParts ? $this->spoolsForParts($main, $parts, $main ? $this->nearestForParts($main, $order->modelFile, $parts) : []) : null, 'color_changes' => $byParts ? null : $order->color_changes]);
        }
        // the parts' spools follow the first colour to its machine (the same colour there, else the first colour), and
        // the spools the page names come along – one machine's only (order 198, 20 Oct 2026: the first colour moved to
        // another machine, the parts kept the old machine's spools, and no machine could print that)
        if ($order->isByParts() && ($chosen || $partSlotIds !== null) && ($main = $order->slot()->first())) {
            // a giant statue: every piece in the chosen colour, whatever a page named per part (docs/AW.md)
            $order->part_plates = $order->isGiant() ? $this->partPlatesOn($main, $order->partPlates(), [], false)
                : $this->partPlatesOn($main, $order->partPlates(), $partSlotIds ?? []);
        }
        // a machine kept for fine work hands the order back when the customer asks for a coarser quality
        if ($order->printer && ! $order->printer->takesQuality($quality)) {
            $dims = is_array($order->check['piece_dims'] ?? $order->check['dims'] ?? null) ? Dimensions::fromArray($order->check['piece_dims'] ?? $order->check['dims']) : null;
            [$printer, $material] = $this->printerAndMaterialFor($dims, $quality) ?? throw new FarmRefusal('no_printer');
            $order->farm_printer_id = $printer->id;
            $order->farm_material_id = $material->id;
            $order->unsetRelation('printer')->unsetRelation('material');
        }
        if ($quoting) {
            $order->save();

            return $this->applyQuote($order);
        }
        DB::transaction(function () use ($order, $from, $first, $restart) {
            $order->save();
            $order->events()->create(['from' => $from, 'to' => FarmOrder::STATUS_UPLOADED, 'actor' => 'user', 'actor_id' => $order->user_id,
                'note' => $first ? 'slice started by the customer' : ($restart ? 'choices changed while slicing: run '.$order->slice_run.' replaces run '.($order->slice_run - 1) : 'reslice')]);
        });
        if (! $first) {
            // the first slice of a waiting order was counted when the order was made (slicesToday counts the day's orders)
            if ($who = $order->user ?? $order->anonymousSession) {
                Cache::add($this->sliceCounterKey($who), 0, now()->endOfDay());
                Cache::increment($this->sliceCounterKey($who));
            }
        }
        PrepareFarmOrder::dispatch($order->id, (int) $order->slice_run);

        return $order;
    }

    /**
     * The admin's process overrides for one order (a drawing: "3 perimeters, gyroid"), then the order is sliced
     * again. Only while nothing was printed yet: an unpaid order, or a paid one still waiting for the admin's
     * approval. Once it stands in the queue, the printer may already be fetching its G-code.
     *
     * @param  array<string, mixed>|null  $overrides
     *
     * @throws FarmRefusal locked
     */
    public function overrideByAdmin(FarmOrder $order, ?array $overrides): FarmOrder
    {
        if (! in_array($order->status, [FarmOrder::STATUS_UPLOADED, FarmOrder::STATUS_SLICED, FarmOrder::STATUS_FAILED, FarmOrder::STATUS_PAID], true)) {
            throw new FarmRefusal('locked');
        }
        $clean = PrintSettings::cleanOverrides($overrides);
        $order->fill(['admin_overrides' => $clean ?: null]);
        if ($order->status !== FarmOrder::STATUS_UPLOADED) {
            $order->fill(['status' => FarmOrder::STATUS_UPLOADED, 'stage' => 'checking', 'error' => null, 'error_detail' => null]);
            if ($order->paid_at === null) {
                $order->fill(['price' => null, 'price_total' => null]);
            }
            $order->save();
            PrepareFarmOrder::dispatch($order->id);
        } else {
            // a slice is waiting or running with the old overrides: it is overtaken (and stopped, docs/AL.md §22) and a
            // new run slices with these
            $order->slice_run = (int) $order->slice_run + 1;
            $order->save();
            PrepareFarmOrder::dispatch($order->id, (int) $order->slice_run);
        }

        return $order;
    }

    /** PLA, PLA+ and silk PLA hold together in one print; PLA and PETG do not. */
    public static function family(?FarmMaterial $m): string
    {
        return preg_match('/^[A-Za-z]+/', (string) $m?->code, $x) ? strtoupper($x[0]) : '';
    }

    /**
     * The colours a raised text can be printed in next to the colour of the plate: other spools of the same machine
     * and of the same family of plastic, with something left on them.
     *
     * @return Collection<int, FarmPrinterSlot>
     */
    public function secondColors(FarmOrder $order, FarmPrinterSlot $main): Collection
    {
        // a design that changes colour at least once (a plate with a text, a picture in colours one on another), or one
        // printed by parts (every part may take another spool of the machine)
        if (! $order->wantedChanges() && ! $order->isByParts()) {
            return collect();
        }

        return $this->secondSpools($main);
    }

    /**
     * The spools a second colour may come from when the first colour sits in several machines: the other spools of
     * every machine that holds the first colour and could print the order (online, the plate fits, takes the quality),
     * each colour once, the main's own machine first. The machine is settled when the second spool is chosen
     * (machineFor): the order goes where both colours are. Every spool knows the first colour's slot on its machine
     * (`main_slot_id`).
     *
     * @return Collection<int, FarmPrinterSlot>
     */
    public function secondSpoolsAcross(FarmPrinterSlot $main, ?FarmOrder $order = null, string $quality = 'standard'): Collection
    {
        $out = collect();
        foreach ($this->firstsAcross($main, $order, $quality) as $first) {
            foreach ($this->secondSpools($first) as $spool) {
                if ($out->contains(fn (FarmPrinterSlot $s) => $s->farm_color_id === $spool->farm_color_id)) {
                    continue;
                }
                $spool->main_slot_id = $first->id;
                $out->push($spool);
            }
        }

        return $out->sortBy(fn (FarmPrinterSlot $s) => self::colorOrder($s->color))->values();
    }

    /**
     * The first colour's slot on every machine that holds it and could print the order (or any order of this quality,
     * before one exists): the main's own machine first, then the ones ready to start.
     *
     * @return Collection<int, FarmPrinterSlot>
     */
    public function firstsAcross(FarmPrinterSlot $main, ?FarmOrder $order = null, string $quality = 'standard'): Collection
    {
        $main->loadMissing(['color.material', 'printer']);
        $dims = $order && is_array($order->check['dims'] ?? null) ? Dimensions::fromArray($order->check['dims']) : null;
        $quality = $this->knownQuality($order ? (string) $order->quality : $quality);

        return FarmPrinterSlot::with(['color.material', 'printer'])
            ->where('farm_color_id', $main->farm_color_id)->where('enabled', true)
            ->whereHas('printer', fn ($q) => $q->where('enabled', true))
            ->get()
            ->filter(fn (FarmPrinterSlot $s) => $s->mayOffer() && ($s->id === $main->id || ($s->printer->isOnline() && $s->printer->takesQuality($quality) && (! $dims || $s->printer->fits($dims)))))
            ->sortBy(fn (FarmPrinterSlot $s) => [$s->id === $main->id ? 0 : 1, $s->printer->readyForAutoStart() ? 0 : 1, $s->id])
            ->values();
    }

    /**
     * The first colour's slot on the machine that holds every colour named with it (the parts of a design, each in a
     * colour of its own): the customer picks colours, the farm the machine – the main's own when it has them all, else
     * the first other one that has (firstsAcross); null when no single machine holds the set.
     *
     * @param  list<int|null>  $colorIds
     */
    public function machineForColors(FarmPrinterSlot $main, array $colorIds, ?FarmOrder $order = null, string $quality = 'standard', bool $toolChangerOnly = false): ?FarmPrinterSlot
    {
        $wanted = array_values(array_unique(array_filter(array_map('intval', $colorIds), fn ($id) => $id > 0 && $id !== (int) $main->farm_color_id)));
        foreach ($this->firstsAcross($main, $order, $quality) as $first) {
            if ($toolChangerOnly && ! $first->printer->isToolChanger()) {
                continue;   // a map in its colours: a tool changer or none
            }
            $held = $this->secondSpools($first)->map(fn (FarmPrinterSlot $s) => (int) $s->farm_color_id)->all();
            if (! array_diff($wanted, $held)) {
                return $first;
            }
        }

        return null;
    }

    /**
     * Which machine an order goes to once its spools are chosen: the first colour's slot as chosen, unless a second or
     * part spool sits in another machine that holds the first colour too – then that machine's slot of the first
     * colour (same colour, same kind; sliced again at payment when it differs from the machine the price was made on).
     *
     * @param  list<int>  $otherSlotIds  the chosen second, change and part spools
     * @return array{slot: FarmPrinterSlot, color: FarmColor, printer: FarmPrinter, enough: bool}|null null = the first colour is gone
     *
     * @throws FarmRefusal when the other spools sit in two different machines
     */
    public function machineFor(FarmOrder $order, FarmPrinterSlot $slot, array $otherSlotIds = []): ?array
    {
        $offers = $this->availableSlots($order);
        $ids = array_values(array_unique(array_filter(array_map('intval', $otherSlotIds), fn ($id) => $id > 0 && $id !== (int) $slot->id)));
        $printers = $ids ? FarmPrinterSlot::whereIn('id', $ids)->pluck('farm_printer_id')->map(fn ($id) => (int) $id)->unique() : collect();
        if ($printers->count() > 1) {
            throw new FarmRefusal('one_machine');   // spools of two machines: no single machine prints that
        }
        $printerId = (int) ($printers->first() ?? $slot->farm_printer_id);
        $offer = $offers->first(fn ($r) => $r['color']->id === (int) $slot->farm_color_id && $r['printer']->id === $printerId)
            ?? $offers->first(fn ($r) => $r['slot']->id === $slot->id);
        if ($offer && $printers->isNotEmpty() && (int) $offer['printer']->id !== $printerId) {
            throw new FarmRefusal('one_machine');   // the other spools' machine does not hold the first colour: no machine prints that
        }

        return $offer;
    }

    /**
     * The spool for every change of a design, from the colours the customer named (by index, bottom to top): the main
     * spool itself (the print goes back to it) or another spool of its machine. A change nobody chose stays in the
     * colour printing at that moment. Spools of another machine are ignored: the order goes where the first colour is.
     *
     * @param  list<array{z: float, hex: string, code: ?string}>  $wanted  the design's changes
     * @param  list<int|null>  $colorIds  a colour per change
     * @return list<array{z: float, slot_id: int, color_id: int}>
     *
     * @throws FarmRefusal when the print would need more spools than one machine holds at once
     */
    public function spoolsForChanges(FarmPrinterSlot $main, array $wanted, array $colorIds): array
    {
        if (! $wanted || ! $colorIds) {
            return [];
        }
        $main->loadMissing('printer');
        $others = $this->secondSpools($main);
        $out = [];
        $used = [(int) $main->farm_color_id];
        foreach (array_values($wanted) as $i => $change) {
            $id = (int) ($colorIds[$i] ?? 0);
            if (! $id) {
                continue;
            }
            $slot = $id === (int) $main->farm_color_id ? $main : $others->first(fn (FarmPrinterSlot $s) => (int) $s->farm_color_id === $id);
            if (! $slot) {
                continue;
            }
            $used[] = $id;
            $out[] = ['z' => round((float) $change['z'], 3), 'slot_id' => (int) $slot->id, 'color_id' => $id];
        }
        // as many colours as the machine has spool positions (ColorLimit, docs/AL.md §19)
        $limit = $main->printer->colorLimit();
        if (count(array_unique($used)) > $limit) {
            throw new FarmRefusal('too_many_colors', ['n' => $limit]);
        }

        return $out;
    }

    /**
     * The separately printed parts of a design (a box and its lid, the plates of a layered picture, the parts of a
     * painted 3MF); [] for a plain upload or a one-piece design.
     *
     * @return list<string>
     */
    public static function designParts(ModelFile $file): array
    {
        if ($file->origin !== 'tool') {
            // a 3MF painted in two colours or more: a part per printed colour (docs/AL.md §14)
            return PaintedColors::partNames($file);
        }
        $kind = (string) $file->origin_ref;
        if (isset(ParametricGenerator::FIELDS[$kind])) {
            // only parts that are objects of their own; the colour layers of a picture or a sign print as one piece – unless
            // the design says its colours must print together on one plate (a medal with its motif flush: body + colours)
            $parts = in_array($kind, self::ASSEMBLED, true) || $file->onePlateRequired() ? ParametricGenerator::partsOf($kind, (array) $file->tool_params) : [];
        } else {
            // the colour splitter's parts too (left out on 8 Oct 2026, ba70ae81, when parts printed only one plate each and
            // an inlay came out as a loose 1.2 mm shell): since one plate takes several filaments (docs/AL.md §10) they print
            // in place together; on a machine without a spool changer they still print one by one (docs/AL.md §14)
            $parts = ModelEditor::partsOf($file);
        }

        return array_values(array_diff($parts, ['all']));
    }

    /** Our generators whose parts are separate objects (a box and its lid…), not the colour layers of one piece. */
    public const ASSEMBLED = ['box', 'vase', 'stamp', 'logo', 'qr', 'lightbox', 'cutter', 'modular',
        // a silhouette pushed into its base (and the post of the hair-tie holder pushed through it): each its own colour
        'notes', 'hair_tie', 'candle_stand',
        // a headband and the decoration pushed into it: laid on the bed side by side, each its own colour
        'headband'];

    /** The name of a part as the tool's page shows it ("Víko", "Deska 2", "Díl 3"); the raw name when none is known. */
    public static function partLabel(?ModelFile $file, string $part): string
    {
        $kind = (string) $file?->origin_ref;
        $n = preg_match('/_([0-9]{1,2})$/', $part, $m) ? $m[1] : null;
        if (MapVillage::isCompositionFile($file)) {
            // a tile of a map: its place in the grid, the mark sunk under it ("Díl B3")
            return __('map.tiles.part', ['l' => MapVillage::labelOf($file, $part)]);
        }
        if ($file && $file->origin !== 'tool' && in_array($part, PaintedColors::partNames($file), true)) {
            // a map in its colours (MapColours): a part is what its colour shows on the map ("Tráva", "Pálené střechy")
            if ($file->toolChangerOnly() && ($what = array_search(strtolower((string) PaintedColors::partHex($file, $part)), array_map('strtolower', MapBuilder::DESIGN), true)) !== false) {
                return __('map.part.'.$what);
            }
            // a generated bust or pet painted by its parts (ModelPainter::auto): its colour says which part it is
            $palette = ! empty($file->tool_params['paint']['auto']) ? array_map('strtolower', (array) ($file->tool_params['paint']['palette'] ?? [])) : [];
            $hex = strtolower((string) PaintedColors::partHex($file, $part));
            // two parts may share a colour (a gold figure with a gold name): the part's own place in the palette comes first,
            // so the name does not read "Figura" a second time
            $same = array_values(array_filter(PaintedColors::partNames($file), fn (string $p) => strtolower((string) PaintedColors::partHex($file, $p)) === $hex));
            $places = array_keys($palette, $hex, true);
            $at = $places[(int) array_search($part, $same, true)] ?? ($places[0] ?? false);
            $word = $at !== false ? (trans('farm.order.auto_part')[$at] ?? null) : null;

            return is_string($word) ? $word : __('edit.colors.part.color', ['n' => $n]);   // a painted upload's parts: "Barva 2" as on /tools/colors
        }
        $stem = $n !== null ? substr($part, 0, -strlen($n) - 1) : $part;
        if (str_starts_with($part, 'bin_')) {
            return __('param.part.bin', ['s' => str_replace('x', ' × ', substr($part, 4))]);
        }
        // the tools of a picture in colours name their parts on their own page (plate, colour n, rim): the same words here,
        // so no part reads "color_1", nor "only the box" (the generic word for a body) outside the box
        $shape = (ParametricGenerator::FAMILY[$kind] ?? null) === 'shape' ? ["param.shape.part.$part.$kind", "param.shape.part.$stem.$kind", "param.shape.part.$stem"] : [];
        foreach ($kind === ArtGenerator::KIND ? ["edit.art.part.$stem"] : (isset(ParametricGenerator::FIELDS[$kind]) ? ["param.part.$part.$kind", ...$shape, "param.part.$part", "param.part.$stem"] : ["edit.$kind.part.$stem", "edit.part.$stem", "param.part.$stem"]) as $key) {
            if (Lang::has($key)) {
                return __($key, ['n' => $n]);
            }
        }

        return $part;
    }

    /**
     * The STL of one part of a design: built again from the stored parameters (our generators) or the part file an
     * editing tool kept. Returns the path and whether the caller has to delete it; null when the part does not exist.
     *
     * @return array{path: string, temp: bool}|null
     */
    public function partStl(ModelFile $file, string $part): ?array
    {
        if (! in_array($part, self::designParts($file), true)) {
            return null;
        }
        if (isset(ParametricGenerator::FIELDS[(string) $file->origin_ref])) {
            $built = app(ParametricGenerator::class)->build((string) $file->origin_ref, (array) $file->tool_params, $part);
            if (($built['meta']['part'] ?? null) !== $part) {
                @unlink($built['path']);

                return null;
            }

            return ['path' => $built['path'], 'temp' => true];
        }
        // a painted upload: its parts made once, in place, when the order is first prepared (about 10 s for the turtle)
        if ($file->origin !== 'tool' && ! app(PaintedColors::class)->ensureParts($file)) {
            return null;
        }
        $path = dirname(Storage::disk(ModelFile::DISK)->path($file->storage_path)).'/parts/'.$part.'.stl';
        if (! is_file($path)) {
            return null;
        }
        // the colour splitter of /tools/colors sets every part at the origin (a download prints on its own): moved back to
        // where it sits in the design, so the parts keep their places on one plate (pieces[].bbox, the tool's own report)
        if ($file->origin === 'tool' && $file->origin_ref === 'colors') {
            $piece = collect((array) ($file->tool_params['pieces'] ?? []))->firstWhere('name', $part);
            if (is_array($piece['bbox'] ?? null) && count($piece['bbox']) >= 3) {
                $moved = sys_get_temp_dir().'/mp_part_'.Str::random(10).'.stl';
                StlFile::translate($path, $moved, [(float) $piece['bbox'][0], (float) $piece['bbox'][1], (float) $piece['bbox'][2]]);

                return ['path' => $moved, 'temp' => true];
            }
        }

        return ['path' => $path, 'temp' => false];
    }

    /**
     * The spools of the first colour's machine nearest to the colours the design names for its parts (a tool's part
     * colours, a painted file's colours), within the machine's number of colours: what the parts start with when by parts
     * is switched on. Before 24 Nov 2026 every part took the first colour (Baku, order 509: the dog and its base both gold,
     * the preview in one colour). A part nearest to the first colour, or with no colour of its own, is left out of the map.
     *
     * @param  list<string>  $parts
     * @return array<string, int> part → colour id
     */
    public function nearestForParts(FarmPrinterSlot $main, ?ModelFile $file, array $parts): array
    {
        if (! $file || count($parts) < 2) {
            return [];
        }
        $main->loadMissing(['color', 'printer']);
        $spools = collect([$main])->concat($this->secondSpools($main));
        $limit = $main->printer->colorLimit();
        $used = [(int) $main->farm_color_id];
        $out = [];
        foreach (array_slice($parts, 1) as $part) {
            $hex = (($file->tool_params['part_colors'][$part]['hex'] ?? null) ?: PaintedColors::partHex($file, $part));
            if (! is_string($hex) || $hex === '') {
                continue;
            }
            // a dual or a triple carries its first colour as `hex` (docs/AL.md §27): where a plain spool is as near, the plain one is taken
            $near = $spools->sortBy(fn (FarmPrinterSlot $s) => Palette::distance((string) $s->color?->hex, $hex) + ($s->color?->isPatterned() ? 0.01 : 0))->first();
            $id = (int) ($near?->farm_color_id ?? 0);
            if (! $id || $id === (int) $main->farm_color_id || (! in_array($id, $used, true) && count($used) >= $limit)) {
                continue;
            }
            $used[] = $id;
            $out[$part] = $id;
        }
        // a map in its colours: roads, paved ground and paths never on one spool (MapColours::separate)
        if ($file->toolChangerOnly()) {
            $hexes = [];
            foreach ($parts as $part) {
                $hexes[$part] = (($file->tool_params['part_colors'][$part]['hex'] ?? null) ?: PaintedColors::partHex($file, $part)) ?: null;
            }
            $map = $spools->mapWithKeys(fn (FarmPrinterSlot $s) => [(int) $s->farm_color_id => (string) $s->color?->hex])->all();
            [$out] = MapColours::separate($hexes, $out, $map, (int) $main->farm_color_id);
            $out = array_filter($out, fn (int $id) => $id !== (int) $main->farm_color_id);
        }

        return $out;
    }

    /**
     * One plate per part, each with the spool the customer named for it (the main spool itself, or another spool of
     * its machine); a part nobody named prints from the main spool. [] when the design has fewer than two parts.
     *
     * The print takes as many colours as the machine of `$main` has spool positions (ColorLimit, docs/AL.md §19): more
     * colours asked for than that, the first one counted, are refused with the machine's number – whether or not this
     * machine holds every one of them (the page offers one machine's spools; the colours picked for the customer are
     * fitted to one machine beforehand, OrderController::preselect).
     *
     * @param  list<string>  $parts
     * @param  array<string, int|null>  $colorIds  part → colour
     * @return list<array{part: string, slot_id: int, color_id: int}>
     *
     * @throws FarmRefusal too_many_colors
     */
    public function spoolsForParts(?FarmPrinterSlot $main, array $parts, array $colorIds): array
    {
        if (count($parts) < 2) {
            return [];
        }
        if (! $main) {
            // no colour chosen yet: the spools are picked on the order page
            return array_map(fn ($part) => ['part' => $part, 'slot_id' => null, 'color_id' => null], $parts);
        }
        $main->loadMissing(['color', 'printer']);
        $limit = $main->printer->colorLimit();
        $asked = array_unique(array_filter(array_merge([(int) $main->farm_color_id], array_map('intval', array_values($colorIds)))));
        if (count($asked) > $limit) {
            throw new FarmRefusal('too_many_colors', ['n' => $limit]);
        }
        $others = $this->secondSpools($main);
        $out = [];
        foreach ($parts as $part) {
            $id = (int) ($colorIds[$part] ?? 0);
            $slot = $id && $id !== (int) $main->farm_color_id ? $others->first(fn (FarmPrinterSlot $s) => (int) $s->farm_color_id === $id) : null;
            $slot ??= $main;
            $out[] = ['part' => $part, 'slot_id' => (int) $slot->id, 'color_id' => (int) $slot->farm_color_id];
        }
        if (count(array_unique(array_merge([(int) $main->farm_color_id], array_column($out, 'color_id')))) > $limit) {
            throw new FarmRefusal('too_many_colors', ['n' => $limit]);
        }

        return $out;
    }

    /**
     * The spools of the parts on the machine of `$main` (the first colour as chosen). A part the page names a spool for
     * (`$wantedSlotIds`, part → slot) gets it when this machine holds it; another machine's spool is refused
     * (`one_machine`: the page offers one machine's spools, and no machine prints a mix). A part nobody named keeps the
     * spool it had when this machine holds it, else takes this machine's spool of the same colour, else the first colour
     * – or, with `$carry` false (payment: the page names every part), the first colour straight away.
     *
     * @param  list<array<string, mixed>>  $plates  the order's part plates (FarmOrder::partPlates)
     * @param  array<string, int|null>  $wantedSlotIds
     * @return list<array<string, mixed>> the plates with the `slot_id` and `color_id` of this machine
     *
     * @throws FarmRefusal one_machine | color_gone | too_many_colors
     */
    public function partPlatesOn(FarmPrinterSlot $main, array $plates, array $wantedSlotIds = [], bool $carry = true): array
    {
        $main->loadMissing(['color', 'printer']);
        $others = $this->secondSpools($main);
        $out = [];
        foreach ($plates as $plate) {
            $wanted = (int) ($wantedSlotIds[(string) $plate['part']] ?? 0);
            $had = (int) ($plate['slot_id'] ?? 0);
            if ($wanted && $wanted !== (int) $main->id) {
                $spool = $others->firstWhere('id', $wanted);
                if (! $spool) {
                    $foreign = FarmPrinterSlot::find($wanted);
                    throw new FarmRefusal($foreign && (int) $foreign->farm_printer_id !== (int) $main->farm_printer_id ? 'one_machine' : 'color_gone');
                }
            } elseif ($wanted || ! $carry || ! $had || $had === (int) $main->id) {
                $spool = $main;
            } else {
                $spool = $others->firstWhere('id', $had) ?? $others->first(fn (FarmPrinterSlot $s) => (int) $s->farm_color_id === (int) ($plate['color_id'] ?? 0)) ?? $main;
            }
            $out[] = ['slot_id' => (int) $spool->id, 'color_id' => (int) $spool->farm_color_id] + $plate;
        }
        $limit = $main->printer->colorLimit();
        if (count(array_unique(array_merge([(int) $main->farm_color_id], array_column($out, 'color_id')))) > $limit) {
            throw new FarmRefusal('too_many_colors', ['n' => $limit]);
        }

        return $out;
    }

    /**
     * Every spool position of the machine of `$first` (the first colour's slot there) in the operator's order, for the
     * chooser of an order by parts (docs/AL.md §19): what sits in it, and whether it may print a part next to the first
     * colour – when not, why (`reason`): empty, main (the first colour itself, or a second spool of it), off (the slot,
     * the colour or its kind is switched off), kind (another family of plastic), manual_only (fed by hand only), low
     * (filament). `offer` true means exactly the spools secondSpools() offers.
     *
     * @return list<array<string, mixed>>
     */
    public function positionsOf(FarmPrinterSlot $first): array
    {
        $first->loadMissing(['color.material', 'printer']);
        $printer = $first->printer;
        $slots = FarmPrinterSlot::with(['color.material'])->where('farm_printer_id', $printer->id)->orderBy('slot')->get();
        $names = SpoolPositions::names($printer, $slots->count());
        $family = self::family($first->color?->material);

        return $slots->values()->map(function (FarmPrinterSlot $s, int $i) use ($first, $printer, $names, $family) {
            $s->setRelation('printer', $printer);
            if ($s->isDetached()) {
                return null;   // a position of the changer that is off the machine (docs/AL.md §24): not there for the customer
            }
            $color = $s->color;
            $reason = match (true) {
                ! $color => 'empty',
                (int) $s->id === (int) $first->id || (int) $color->id === (int) $first->farm_color_id => 'main',
                ! $s->enabled || ! $color->enabled || ! ($color->material?->enabled ?? true) => 'off',
                self::family($color->material) !== $family => 'kind',
                ! $s->kindFitsPrinter() => 'manual_only',
                $s->availableGrams() < self::MIN_SPOOL_G => 'low',
                default => null,
            };
            $own = trim((string) ($s->getAttributes()['label'] ?? ''));

            $label = $own !== '' ? $own : ($names[$i] ?? __('farm.position.generic', ['n' => $i + 1]));

            // `place` = the position in the operator's words with the machine ("Farm U #3 · ACE 3"): the admin's view (docs/AL.md §20)
            return ['slot' => $s->id, 'n' => (int) $s->slot, 'label' => $label,
                'color_id' => $color?->id, 'name' => $color?->displayName(), 'kind' => $color?->kindLabel(), ...($color?->look() ?? []), 'hex' => $color?->hex, 'finish' => $color?->material?->finish, 'photo' => $color?->customerPhoto(),
                'code' => $s->code(), 'place' => $printer->name.' · '.$label, 'main' => (int) $s->id === (int) $first->id, 'offer' => $reason === null, 'reason' => $reason];
        })->filter()->values()->all();
    }

    /**
     * The other spools of the same machine a second colour can come from: same plastic family, at least MIN_SPOOL_G left, and a kind
     * the machine may feed (a kind that breaks in the changer only from a manual printer, FarmPrinterSlot::kindFitsPrinter).
     */
    public function secondSpools(FarmPrinterSlot $main): Collection
    {
        $main->loadMissing('color.material');

        return FarmPrinterSlot::with(['color.material', 'printer'])
            ->where('farm_printer_id', $main->farm_printer_id)->where('id', '!=', $main->id)
            ->where('enabled', true)->whereNotNull('farm_color_id')
            ->whereHas('color', fn ($q) => $q->where('enabled', true))
            ->get()
            ->filter(fn (FarmPrinterSlot $s) => $s->color->id !== $main->color?->id && self::family($s->color->material) === self::family($main->color?->material) && $s->availableGrams() >= self::MIN_SPOOL_G && $s->mayOffer())
            ->values();
    }

    /**
     * A spool with less than this left is not offered at all: not as the first colour, nor as a second one in a set
     * (Roman, 29 Nov 2026: a black with 31 g was in the sets of the Kobra X). A print that needs more sees its colour greyed
     * (`enough` of the first colour; `short_for` of a second spool names the parts it cannot print, OrderController).
     */
    public const MIN_SPOOL_G = 50;

    /** The groups of the colour window in the order a list of colours shows them: colours, then white, grey, black. */
    private const HUE_ORDER = ['red', 'orange_yellow', 'brown_beige', 'green', 'blue_violet', 'special', 'white_grey', 'black'];

    /**
     * Where a colour stands in a list: by hue (Palette::hue), within a hue from light to dark, white, grey and black
     * at the end; the name decides between equals.
     *
     * @return array{0: int, 1: float, 2: string}
     */
    public static function colorOrder(FarmColor $color): array
    {
        $hex = preg_match('/^#?[0-9a-f]{6}$/i', (string) $color->hex) ? '#'.ltrim((string) $color->hex, '#') : '#808080';
        $hue = $color->isPatterned() ? 'special' : Palette::hue($hex, (string) $color->material?->finish, (string) $color->name);

        return [(int) array_search($hue, self::HUE_ORDER, true), -round(Palette::lab($hex)[0], 3), Str::lower((string) $color->displayName())];
    }

    /**
     * Colours on offer before an order exists: every enabled colour loaded in an enabled slot of an enabled, online
     * printer that takes this quality, with at least MIN_SPOOL_G left; one entry per colour (a machine ready to start
     * first, then the smaller plate), in the order of the colour window (colorOrder). A colour of a kind that breaks
     * in the changer counts only from a printer in manual mode (FarmPrinterSlot::kindFitsPrinter) – the same rule the
     * admin's slot forms keep, kept here too for slots loaded before the kind got its flag.
     *
     * @return Collection<int, array{slot: FarmPrinterSlot, color: FarmColor, printer: FarmPrinter}>
     */
    public function offeredColors(string $quality = 'standard'): Collection
    {
        $quality = $this->knownQuality($quality);

        return FarmPrinterSlot::with(['color.material', 'printer'])
            ->where('enabled', true)->whereNotNull('farm_color_id')
            ->whereHas('printer', fn ($q) => $q->where('enabled', true))
            ->whereHas('color', fn ($q) => $q->where('enabled', true)->whereHas('material', fn ($m) => $m->where('enabled', true)))
            ->get()
            ->filter(fn (FarmPrinterSlot $s) => $s->printer->isOnline() && $s->printer->takesQuality($quality) && $s->availableGrams() >= self::MIN_SPOOL_G && $s->mayOffer())
            ->sortBy(fn (FarmPrinterSlot $s) => [$s->printer->readyForAutoStart() ? 0 : 1, $s->printer->bedVolume(), $s->id])
            ->unique('farm_color_id')
            ->sortBy(fn (FarmPrinterSlot $s) => self::colorOrder($s->color))
            ->map(fn (FarmPrinterSlot $s) => ['slot' => $s, 'color' => $s->color, 'printer' => $s->printer])
            ->values();
    }

    /**
     * Colours the customer can have right now: every enabled kind loaded in an enabled slot of an online printer that
     * prints this order's G-code (same machine profile), with enough filament left after what is already promised.
     * The kind's temperatures go into the G-code when the print is sent (GcodeSlot), so PLA, PLA+ and PETG mix freely.
     * One entry per colour – the customer picks a colour, the farm the machine (machineFor) – with every spool of that
     * colour that could print it (`spools`, the entry's own first) and their codes ("U33"), in the order of the colour window.
     *
     * @return Collection<int, array{slot: FarmPrinterSlot, color: FarmColor, printer: FarmPrinter, enough: bool, codes: list<string>, spools: Collection<int, FarmPrinterSlot>}>
     */
    public function availableColors(FarmOrder $order, bool $changerOnly = false): Collection
    {
        // one entry per colour: prefer a slot with enough filament, the machine the order is sliced for, then the one
        // that can start soonest; a design that must print on one plate sees the machines that change spools alone
        $slots = $this->availableSlots($order)
            ->filter(fn ($r) => ! $changerOnly || $r['printer']->printsColoursOf($order->modelFile))
            ->sortBy(fn ($r) => [$r['enough'] ? 0 : 1, $r['printer']->id === $order->farm_printer_id ? 0 : 1, $r['printer']->readyForAutoStart() ? 0 : 1, $r['slot']->id])
            ->values();
        $spools = $slots->groupBy(fn ($r) => $r['color']->id)->map(fn ($rows) => $rows->map(fn ($r) => $r['slot'])->unique('id')->values());

        return $slots->unique(fn ($r) => $r['color']->id)
            ->sortBy(fn ($r) => self::colorOrder($r['color']))
            ->map(fn ($r) => $r + ['spools' => $spools[$r['color']->id], 'codes' => $spools[$r['color']->id]->map(fn (FarmPrinterSlot $s) => $s->code())->unique()->values()->all()])
            ->values();
    }

    /**
     * Every slot that could print this order, machine by machine (a colour loaded in two machines is here twice); a
     * spool with less than MIN_SPOOL_G left is not among them.
     *
     * @return Collection<int, array{slot: FarmPrinterSlot, color: FarmColor, printer: FarmPrinter, enough: bool}>
     */
    public function availableSlots(FarmOrder $order): Collection
    {
        // a giant statue: the largest piece decides what a machine takes
        $dims = $order->isGiant() ? $order->modelFile?->largestPartDims() : (is_array($order->check['dims'] ?? null) ? Dimensions::fromArray($order->check['dims']) : null);
        // not prepared yet (a big model waiting for the choices): the file's own box in the chosen unit and size
        $dims ??= is_array($order->modelFile?->bbox) ? Dimensions::fromArray($order->modelFile->bbox)->scaled((float) ($order->unit_scale ?: 1) * (float) ($order->scale ?: 1)) : null;
        if (! $dims) {
            return collect();
        }
        $need = (float) ($order->est_grams ?? 0) * 1.05 + 5;   // purge line and a little reserve

        return FarmPrinterSlot::with(['color.material', 'printer'])
            ->where('enabled', true)->whereNotNull('farm_color_id')
            ->whereHas('printer', fn ($q) => $q->where('enabled', true))
            ->whereHas('color', fn ($q) => $q->where('enabled', true)->whereHas('material', fn ($m) => $m->where('enabled', true)))
            ->get()
            // any machine of the farm the model goes on and that takes this quality: a colour on another machine means
            // slicing again for it at payment
            ->filter(fn (FarmPrinterSlot $s) => $s->printer->isOnline() && $s->printer->fits($dims) && $s->printer->takesQuality((string) $order->quality) && $s->availableGrams() >= self::MIN_SPOOL_G && $s->mayOffer())
            // a giant statue: the material is bought for it when the operator approves, not taken from the spool
            ->map(fn (FarmPrinterSlot $s) => ['slot' => $s, 'color' => $s->color, 'printer' => $s->printer, 'enough' => $order->isGiant() || $s->availableGrams() >= $need])
            ->values();
    }

    /**
     * What this order costs on a given printer: the print (computed in crowns, where the rates are defined), the
     * designer's reward, the parcel; everything the customer pays in the currency asked for.
     *
     * @param  FarmMaterial|null  $material  the kind of the chosen colour; before a colour is chosen, the order's kind
     * @param  string|null  $country  where it is delivered (sets the parcel price and, once config says so, the VAT)
     * @param  string|null  $currency  CZK | EUR; the order's own when not given
     * @return array<string,mixed> price breakdown
     */
    public function priceFor(FarmOrder $order, FarmPrinter $printer, ?string $delivery = null, ?FarmMaterial $material = null, ?string $country = null, ?string $currency = null): array
    {
        $delivery ??= $order->delivery;
        $material ??= $order->material;
        $currency = strtoupper((string) ($currency ?: $order->currency ?: Money::CZK));
        $country = Shipping::isLocal($delivery) ? 'CZ' : strtoupper((string) ($country ?: ($order->shipping_address['country'] ?? 'CZ')));

        // a giant statue: the sums of its pieces (the farm side writes the sliced minutes and grams of every piece back into
        // part_plates), the packing in the fixed fee; est_* where the pieces say nothing
        $minutes = (int) $order->est_minutes;
        $grams = (float) $order->est_grams;
        $packing = 0.0;
        if ($order->isGiant()) {
            $minutes = (int) array_sum(array_column($order->partPlates(), 'minutes')) ?: $minutes;
            $grams = (float) array_sum(array_column($order->partPlates(), 'grams')) ?: $grams;
            $packing = GiantPacking::price($grams);
        }
        $price = $this->prices->price($minutes, $grams, [
            'hourly_rate' => $printer->hourly_rate ?? (float) $this->settings->get('hourly_rate'),
            'price_per_gram' => (float) $material->price_per_gram,
            'fixed_fee' => (float) $this->settings->get('fixed_fee') + $packing,
            'min_price' => (float) $this->settings->get('min_price'),
            'vat_percent' => $this->shipping->vatPercent($country),
            'rounding' => (float) $this->settings->get('rounding'),
            'time_factor' => $printer->time_factor,
            'weight_factor' => $printer->weight_factor,
            'currency' => Money::CZK,
        ]);
        $price = $this->withRoyalty($order, $this->withSeriesPrice($order, $this->withCharmPrice($order, $this->withStatuePrice($order, $price))));
        $parcel = $this->shipping->price($delivery, $country, $this->shipping->parcelGrams($order), $currency);

        // THE one place a price is made: a usable discount code takes its share off the print price here (App\Domain\Affiliate\Coupons),
        // so the page, the quote, the stored price, the credit held and the card's amount are all this number (docs/AT.md §3)
        $breakdown = $this->coupons->applyToPrice($order, self::inCurrency($price, $currency, (float) $parcel?->amount), (float) $price['print_total']);
        $series = $order->isSeries() ? $this->seriesBlock($order, $price) : null;

        $giantBlock = $order->isGiant() ? ['giant' => $this->giantBlock($order, $breakdown, $minutes, $grams)] : [];

        return $breakdown + $giantBlock + ($series ? ['series' => $series] : []) + ['delivery' => $delivery, 'country' => Shipping::isLocal($delivery) ? null : $country,
            // a plate of several filaments: how often the machine changes the spool (the purge is in the grams already; the time in the minutes)
            'changes' => (int) ($order->slice_result['changes'] ?? 0)];
    }

    /**
     * The trophy series block of a price (docs/AX.md §19): the pieces, the band of their figure, the price of one piece and of all of
     * them (in crowns, before a code). Only for a series order (FarmOrder::isSeries).
     *
     * @param  array<string,mixed>  $price  computed in crowns, with the series price applied
     * @return array{pieces: int, unit: float, total: float, size_mm: float, band_mm: float}|null
     */
    private function seriesBlock(FarmOrder $order, array $price): ?array
    {
        $fixed = $price['statue'] ?? null;
        if (! is_array($fixed) || ($fixed['kind'] ?? null) !== 'trophy_series') {
            return null;
        }

        return ['pieces' => (int) $fixed['copies'], 'unit' => (float) $fixed['unit'], 'total' => (float) $fixed['total'], 'size_mm' => (float) $fixed['size_mm'], 'band_mm' => (float) $fixed['band_mm']];
    }

    /**
     * The `giant` block of a price (docs/AW.md §A): the height, the parts, the grams and minutes the price is made of, the days
     * of printing, the boxes, whether it goes as a parcel, and the deposit: {share, amount, rest, rest_paid_at} when the price
     * reaches `giant_deposit_from` (CZK), null below it or with the setting at 0. A deposit already paid keeps its date.
     *
     * @param  array<string,mixed>  $breakdown  the price in the order's currency
     * @return array<string,mixed>
     */
    private function giantBlock(FarmOrder $order, array $breakdown, int $minutes, float $grams): array
    {
        $from = (float) $this->settings->get('giant_deposit_from');
        $share = (float) config('farm.giant.deposit_share', 0.6);
        $czk = (float) ($breakdown['czk']['print_total'] ?? $breakdown['print_total']);
        $total = (float) $breakdown['total'];
        // a statue sold by an offer (above the inquiry line, GiantInquiries) is always 60 % in advance, the rest before shipping or at pickup
        $inquiry = app(GiantInquiries::class)->asks($total, (string) ($breakdown['currency'] ?? Money::CZK));
        $deposit = null;
        // a map of tiles is paid whole: the deposit is the giant statue's alone
        if (($inquiry || ($from > 0 && $czk >= $from)) && $share > 0 && $share < 1 && ! MapVillage::isCompositionFile($order->modelFile)) {
            $amount = min($total, (float) ceil($total * $share - 1e-9));
            $deposit = ['share' => $share, 'amount' => $amount, 'rest' => round($total - $amount, 2), 'rest_paid_at' => $order->price['giant']['deposit']['rest_paid_at'] ?? null];
        }

        $parts = count($order->partPlates()) ?: ($order->modelFile ? count(ModelEditor::partsOf($order->modelFile)) : 0);
        $machines = $this->giantMachines($order->modelFile?->largestPartDims(), $order->farm_color_id ? (int) $order->farm_color_id : null, $order->material?->code);

        return [
            'height_cm' => $order->modelFile?->tool_params['height_cm'] ?? null,
            'parts' => $parts,
            'grams' => round($grams, 1), 'minutes' => $minutes, 'machines' => $machines, 'days' => GiantStatue::days($minutes, $parts, $machines),
            'boxes' => GiantPacking::boxes($grams), 'parcel' => GiantPacking::parcelAllowed($grams), 'deposit' => $deposit,
        ];
    }

    /**
     * How many machines print a giant statue's pieces side by side: the enabled printers of the farm that take the largest piece and hold a
     * spool of the colour (before a colour is chosen: of the material kind, any colour), capped by `farm.giant.max_printers` when above 0 and by
     * `farm.giant.days_machines` (a ceiling only). At least 1.
     */
    public function giantMachines(?Dimensions $largest, ?int $colorId = null, ?string $materialCode = null): int
    {
        $n = $this->printers()
            ->filter(fn (FarmPrinter $p) => $largest === null || $p->fits($largest))
            ->filter(fn (FarmPrinter $p) => $p->slots()->fed()->where('enabled', true)->whereHas('color', function ($c) use ($colorId, $materialCode) {
                $c->where('enabled', true);
                if ($colorId) {
                    $c->where('id', $colorId);
                } elseif ($materialCode) {
                    $c->whereHas('material', fn ($m) => $m->where('code', $materialCode));
                }
            })->exists())
            ->count();
        foreach ([(int) config('farm.giant.max_printers', 0), (int) config('farm.giant.days_machines', 0)] as $cap) {
            if ($cap > 0) {
                $n = min($n, $cap);
            }
        }

        return max(1, $n);
    }

    /**
     * The plates of a giant statue: one per piece of the file (the pieces, the pins, the keys), each with the spool of the
     * chosen colour (all in one colour; none yet when no colour is chosen) and the cut's numbers: n, layer, the estimate of
     * its minutes and grams on this machine and kind, its box as it lies on the plate (docs/AW.md §A).
     *
     * @return list<array<string, mixed>>
     */
    private function giantPlates(ModelFile $file, ?FarmPrinterSlot $main, ?FarmPrinter $printer, ?FarmMaterial $material, string $quality): array
    {
        if (! $printer || ! $material) {
            return [];
        }
        $map = collect((array) ($file->tool_params['report']['map'] ?? []))->keyBy('part');
        $out = [];
        foreach ($this->quotes->partRows($file, $printer, $material, $quality) as $row) {
            $at = $map[$row['part']] ?? null;
            $out[] = ['part' => $row['part'], 'slot_id' => $main?->id, 'color_id' => $main?->farm_color_id, 'copies' => 1,
                'n' => $at ? (int) $at['n'] : null, 'layer' => $at ? (int) ($at['layer'] ?? ($at['cell'][2] ?? 0)) : null,
                'minutes' => $row['minutes'], 'grams' => $row['grams'], 'dims' => $row['dims']];
        }

        return $out;
    }

    /**
     * The price of an estimate that belongs to no saved order: minutes and grams on a machine and kind, run through priceFor on an
     * order that is never stored, so the page's range and the order's price are one function (docs/AW.md §D.4).
     *
     * @return array<string,mixed>
     */
    public function priceOfEstimate(int $minutes, float $grams, FarmPrinter $printer, FarmMaterial $material, bool $giant = false, ?string $currency = null): array
    {
        $order = (new FarmOrder)->forceFill(['est_minutes' => $minutes, 'est_grams' => $grams, 'copies' => 1, 'quality' => 'standard', 'giant' => $giant,
            'delivery' => Shipping::PICKUP, 'currency' => $currency ?: Money::CZK, 'kind' => FarmOrder::KIND_PRINT]);
        if ($giant) {
            $order->forceFill(['part_plates' => [['part' => 'estimate', 'minutes' => $minutes, 'grams' => $grams]], 'by_parts' => true]);
        }
        $order->setRelation('material', $material);
        $order->setRelation('printer', $printer);

        return $this->priceFor($order, $printer, Shipping::PICKUP, $material, null, $currency ?: Money::CZK);
    }

    /**
     * A statue made from a photo costs exactly the fixed price of its size (StatuePrice), whether the computed one is more or less:
     * the tool page promised it ("Objednat za 350 Kč"; F26-000253, 9 Dec 2026: four walls and solid ankles computed 443 Kč for a
     * 350 Kč trophy, Roman: the fixed price holds). Above the last tier the tier is only a floor and a dearer computed price wins.
     * The lines stay consistent: the fixed line grows by the difference, so time + material + fixed = net and net + vat = print price.
     *
     * @param  array<string,mixed>  $price  computed in crowns
     * @return array<string,mixed>
     */
    private function withStatuePrice(FarmOrder $order, array $price): array
    {
        $statue = $order->isGiant() ? null : $this->statues->forOrder($order);
        if (! $statue || (empty($statue['within']) && (float) $statue['total'] <= (float) $price['print_total'])) {
            return $price;
        }
        $total = (float) $statue['total'];
        $net = round($total / (1 + (float) $price['inputs']['vat_percent'] / 100), 2);

        return [
            'fixed' => round($net - (float) $price['time'] - (float) $price['material'], 2), 'min_price_applied' => false,
            'net' => $net, 'vat' => round($total - $net, 2), 'print_total' => $total, 'rounding_added' => 0.0,
            'total' => round($total + (float) $price['shipping'], 2), 'statue' => $statue,
        ] + $price;
    }

    /**
     * A key ring / charm from a picture with a price band saved (CharmPrice) costs exactly that band's price, whether it is more or
     * less than the computed one: the page showed it. No band saved, no charm, or a piece over the last band: the computed price,
     * untouched. The lines stay consistent as for a statue, and the result carries the same `statue` key (the share of a partly
     * printed order, OrderFlow::shareOfPrice, reads it).
     *
     * @param  array<string,mixed>  $price  computed in crowns
     * @return array<string,mixed>
     */
    private function withCharmPrice(FarmOrder $order, array $price): array
    {
        $charm = $this->charms->forOrder($order);
        if (! $charm) {
            return $price;
        }
        $total = (float) $charm['total'];
        $net = round($total / (1 + (float) $price['inputs']['vat_percent'] / 100), 2);

        return [
            'fixed' => round($net - (float) $price['time'] - (float) $price['material'], 2), 'min_price_applied' => false,
            'net' => $net, 'vat' => round($total - $net, 2), 'print_total' => $total, 'rounding_added' => 0.0,
            'total' => round($total + (float) $price['shipping'], 2), 'statue' => $charm,
        ] + $price;
    }

    /**
     * A series of trophies ordered as one order (docs/AX.md §19) costs exactly its pieces × the band of its figure (TrophySeriesPrice),
     * whatever the computation says: the page showed that number. The lines stay consistent as for a statue, and the result carries the
     * same `statue` key (the share of a partly printed order, OrderFlow::shareOfPrice, reads it). A series without a band keeps the
     * computed price (it is not ordered that way: the page sends an inquiry).
     *
     * @param  array<string,mixed>  $price  computed in crowns
     * @return array<string,mixed>
     */
    private function withSeriesPrice(FarmOrder $order, array $price): array
    {
        $fixed = $this->seriesPrices->forOrder($order);
        if (! $fixed) {
            return $price;
        }
        $total = (float) $fixed['total'];
        $net = round($total / (1 + (float) $price['inputs']['vat_percent'] / 100), 2);

        return [
            'fixed' => round($net - (float) $price['time'] - (float) $price['material'], 2), 'min_price_applied' => false,
            'net' => $net, 'vat' => round($total - $net, 2), 'print_total' => $total, 'rounding_added' => 0.0,
            'total' => round($total + (float) $price['shipping'], 2), 'statue' => $fixed,
        ] + $price;
    }

    /**
     * The breakdown in the currency the customer pays in. What is charged (print, reward, total) is rounded the way
     * prices are (euros up to 0.10); the lines that only explain the print (time, material, fee, net) are plain
     * conversions, and the VAT line is what is left, so the lines always add up to the print price.
     * `royalty_unit` stays in crowns: it is the frozen per-piece reward the designer's account is credited from.
     *
     * @param  array<string,mixed>  $price  computed in crowns
     * @return array<string,mixed>
     */
    private static function inCurrency(array $price, string $currency, float $shipping): array
    {
        $charged = fn (float $czk) => Money::czk($czk)->to($currency)->amount;
        $plain = fn (float $czk) => Money::czk($czk)->exactly($currency)->amount;
        $print = $charged((float) $price['print_total']);
        $royalty = $charged((float) $price['royalty']);
        $net = $plain((float) $price['net']);

        return [
            'currency' => $currency,
            'time' => $plain((float) $price['time']), 'material' => $plain((float) $price['material']), 'fixed' => $plain((float) $price['fixed']),
            'net' => $net, 'vat' => round($print - $net, 2), 'print_total' => $print, 'rounding_added' => $plain((float) $price['rounding_added']),
            'royalty' => $royalty, 'shipping' => round($shipping, 2), 'total' => round($print + $royalty + $shipping, 2),
        ] + ($currency === Money::CZK ? [] : ['czk' => ['print_total' => $price['print_total'], 'royalty' => $price['royalty'], 'rate' => Money::rate()]]) + $price;
    }

    /**
     * An order that is not paid yet follows the currency its customer sees prices in (they may switch Kč / € or
     * top up in the other one meanwhile); a paid order keeps the currency it was paid in for good.
     */
    public function alignCurrency(FarmOrder $order, string $currency): FarmOrder
    {
        if ($order->paid_at !== null || $order->status !== FarmOrder::STATUS_SLICED || $order->currency === $currency || ! $order->printer || ! $order->material) {
            return $order;
        }
        $price = $this->priceFor($order, $order->printer, Shipping::PICKUP, null, null, $currency);
        $order->forceFill(['currency' => $currency, 'price' => $price, 'price_total' => $price['total']])->save();

        return $order;
    }

    /**
     * The code on the order was applied or taken off: the stored price follows (the same priceFor as everything else).
     * Only an unpaid order that has been priced.
     */
    public function reprice(FarmOrder $order): FarmOrder
    {
        $order->unsetRelation('promoCode');
        if ($order->paid_at !== null || $order->status !== FarmOrder::STATUS_SLICED || ! $order->printer || ! $order->material) {
            return $order;
        }
        $price = $this->priceFor($order, $order->printer, Shipping::PICKUP, null, null, (string) $order->currency);
        $order->forceFill(['price' => $price, 'price_total' => $price['total']])->save();

        return $order;
    }

    /**
     * A designer's model costs the print plus the designer's reward: per piece what the card asks, at most 30 % of
     * the print price of one piece (without delivery), in whole crowns. The whole reward is the designer's.
     * Nothing is added for the customer's own file, nor for a designer printing their own model.
     *
     * @param  array<string,mixed>  $price
     * @return array<string,mixed>
     */
    private function withRoyalty(FarmOrder $order, array $price): array
    {
        $unit = self::royaltyPerPiece($order->designer_model_id ? $order->designerModel : null, $order->user_id, (float) $price['print_total'], (int) $order->copies);
        $royalty = round($unit * max(1, (int) $order->copies), 2);

        return ['royalty_unit' => $unit, 'royalty' => $royalty, 'total' => round((float) $price['total'] + $royalty, 2)] + $price;
    }

    public static function royaltyPerPiece(?DesignerModel $card, ?int $customerId, float $printTotal, int $copies): float
    {
        if (! $card || $card->profile?->user_id === $customerId) {
            return 0.0;
        }
        $cap = (float) config('catalog.royalty_cap', 0.30) * $printTotal / max(1, $copies);

        return (float) floor(min((float) $card->royalty_czk, $cap));
    }

    /**
     * Material kinds loaded in an enabled slot of an enabled printer (or of one printer) right now, the cheapest per gram first.
     *
     * @return Collection<int, FarmMaterial>
     */
    public function loadedMaterials(?FarmPrinter $printer = null): Collection
    {
        $counts = FarmPrinterSlot::query()->where('farm_printer_slots.enabled', true)
            ->join('farm_colors', 'farm_colors.id', '=', 'farm_printer_slots.farm_color_id')
            ->join('farm_printers', 'farm_printers.id', '=', 'farm_printer_slots.farm_printer_id')
            ->where('farm_colors.enabled', true)->where('farm_printers.enabled', true)
            // a position of a changer that is off its machine holds nothing the farm can print from (docs/AL.md §24)
            ->where(fn ($w) => $w->where('farm_printer_slots.slot', FarmPrinter::DIRECT_SLOT)->orWhere('farm_printers.changer_attached', true))
            ->when($printer, fn ($q) => $q->where('farm_printers.id', $printer->id))
            ->groupBy('farm_colors.farm_material_id')
            ->selectRaw('farm_colors.farm_material_id as id, count(*) as n')->pluck('n', 'id');

        return FarmMaterial::where('enabled', true)->whereIn('id', $counts->keys())->get()
            ->sortBy(fn (FarmMaterial $m) => [$m->price_per_gram, -$counts[$m->id], $m->sort])->values();
    }

    /** The printer an order is sliced for: one that has this material loaded, online ones first. */
    public function printerFor(FarmMaterial $material): ?FarmPrinter
    {
        return FarmPrinter::where('enabled', true)
            ->whereHas('slots', fn ($q) => $q->fed()->where('enabled', true)->whereHas('color', fn ($c) => $c->where('farm_material_id', $material->id)))
            ->get()
            ->sortBy(fn (FarmPrinter $p) => [$p->isOnline() ? 0 : 1, $p->id])
            ->first();
    }

    /** Enabled printers with at least one spool loaded. */
    public function printers(): Collection
    {
        return FarmPrinter::where('enabled', true)
            ->whereHas('slots', fn ($q) => $q->fed()->where('enabled', true)->whereHas('color', fn ($c) => $c->where('enabled', true)))
            ->get();
    }

    /** The biggest plate of the farm: what the start page promises. */
    public function largestBed(): ?Dimensions
    {
        $p = FarmPrinter::where('enabled', true)->get()->sortByDesc(fn (FarmPrinter $p) => $p->bedVolume())->first();

        return $p ? new Dimensions($p->bed_x, $p->bed_y, $p->bed_z) : null;
    }

    /**
     * The machine and kind an order starts on: the cheapest loaded kind on a machine that takes the model (the raw
     * size, before orientation, so a loose fit) and this quality, online ones first; the kind the calculation was
     * made for (PLA, PETG…) before the others when it is loaded; null when the model fits no machine at all.
     *
     * @return array{0: FarmPrinter, 1: FarmMaterial}|null
     */
    private function printerAndMaterialFor(?Dimensions $dims, string $quality, ?string $materialCode = null): ?array
    {
        $printers = $this->printers()
            ->filter(fn (FarmPrinter $p) => $dims === null || $p->fits($dims))
            ->filter(fn (FarmPrinter $p) => $p->takesQuality($quality));
        foreach ($this->loadedMaterials()->sortBy(fn (FarmMaterial $m) => $materialCode !== null && $m->code === $materialCode ? 0 : 1) as $material) {
            $printer = $printers
                ->filter(fn (FarmPrinter $p) => $p->slots()->fed()->where('enabled', true)->whereHas('color', fn ($c) => $c->where('farm_material_id', $material->id))->exists())
                ->sortBy(fn (FarmPrinter $p) => [$p->isOnline() ? 0 : 1, $p->bedVolume(), $p->id])
                ->first();
            if ($printer) {
                return [$printer, $material];
            }
        }

        return null;
    }

    /** Orders made and slices asked for today: by an account, or by a guest's anonymous session (its orders without an account). */
    public function slicesToday(User|AnonymousSession $who): int
    {
        $orders = $who instanceof User
            ? FarmOrder::where('user_id', $who->id)
            : FarmOrder::where('anonymous_session_id', $who->id)->whereNull('user_id');

        return (int) Cache::get($this->sliceCounterKey($who), 0) + $orders->where('created_at', '>=', now()->startOfDay())->count();
    }

    private function assertDailyLimit(User|AnonymousSession|null $who): void
    {
        $limit = (int) $this->settings->get('daily_slices_per_user');
        if ($who && $limit > 0 && ! ($who instanceof User && $who->isAdmin()) && $this->slicesToday($who) >= $limit) {
            throw new FarmRefusal('daily_limit', ['limit' => $limit]);
        }
    }

    private function sliceCounterKey(User|AnonymousSession $who): string
    {
        return 'farm:reslices:'.($who instanceof User ? $who->id : 's'.$who->id).':'.now()->toDateString();
    }

    private function knownQuality(string $q): string
    {
        return array_key_exists($q, (array) $this->settings->get('qualities')) ? $q : 'standard';
    }

    private function knownStrength(string $s): string
    {
        return array_key_exists($s, (array) $this->settings->get('strengths')) ? $s : 'standard';
    }
}
