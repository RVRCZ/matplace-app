<?php

namespace App\Domain\Farm;

use App\Domain\Affiliate\Affiliates;
use App\Domain\Affiliate\Coupons;
use App\Domain\Files\PaintedColors;
use App\Domain\Tools\MapTileOrders;
use App\Domain\YouTube\FarmVideos;
use App\Engines\Shipping\ShippingCarrier;
use App\Engines\Shipping\ShippingFailed;
use App\Jobs\BuildFarmTimelapse;
use App\Jobs\PrepareFarmOrder;
use App\Mail\FarmAdminAlert;
use App\Mail\FarmOrderStatus;
use App\Models\FarmCommand;
use App\Models\FarmOrder;
use App\Models\FarmPrinterSlot;
use App\Models\FarmPrintJob;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Support\Money;
use App\Support\Track;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * The only place an order changes its status. Every move checks the allowed transitions, writes the history,
 * moves the credit (hold → capture / give back), tells the customer and – for a payment, the first plate starting
 * on an agent's machine, the last plate done, a failure, a print that stopped and waits for a word, or the customer's
 * cancellation – the operator (alertAdmin).
 *
 * A print that ends on the printer unfinished (docs/AL.md §25): stopped by a person there or cancelled from the printer's
 * card (`print_cancelled`), or failed by the printer (`print_failed`) – the paid order goes to "stopped" and waits for
 * the operator: reprint() or a cancellation. Nothing prints again by itself, with one exception that is off by default
 * (printsAgain).
 */
final class OrderFlow
{
    /** The customer hears about these; the rest is internal. */
    private const NOTIFY = [
        FarmOrder::STATUS_QUEUED, FarmOrder::STATUS_PRINTING, FarmOrder::STATUS_DONE,
        FarmOrder::STATUS_HANDED_OVER, FarmOrder::STATUS_FAILED, FarmOrder::STATUS_CANCELLED, FarmOrder::STATUS_STOPPED,
    ];

    /** The kinds of mail the operator can switch off one by one in the farm's settings (`notify_<kind>`). */
    public const ADMIN_KINDS = ['paid', 'printing', 'done', 'problem', 'paused', 'inquiry', 'partner'];

    /** A camera picture bigger than this is shrunk before it rides along with the "done" mail, or left out. */
    public const SNAPSHOT_MAX_BYTES = 300 * 1024;

    /** The order being paid right now: what its queueing would say goes into the one "paid" mail, not into a second one. */
    private ?int $paying = null;

    /** The order going back to the queue to be printed again right now (on its own, or on the operator's word): its money stays held, the customer hears "we print it again". */
    private ?int $reprinting = null;

    /** How a print ends on the printer without being finished: the printer failed it, or somebody stopped it (at the printer, or the print alone from the admin). */
    public const STOP_CODES = ['print_failed', 'print_cancelled'];

    /** The only end that may be printed again on its own, when the farm's setting allows it: the printer's own failure. Never a person's decision. */
    public const AUTO_REPRINT_CODES = ['print_failed'];

    /** How many times a failed start is printed again on its own before the order waits for the operator. */
    public const AUTO_REPRINTS = 1;

    /** "Before the first layer": the failed job got less far than this (per cent). */
    public const AUTO_REPRINT_BELOW_PERCENT = 1.0;

    public function __construct(private readonly Wallet $wallet, private readonly FarmSettings $settings, private readonly OrderService $orders, private readonly Shipping $shipping, private readonly ShippingCarrier $carrier) {}

    /**
     * The terms were agreed by the button in Maty's talk instead of a tick on the page (docs/AN.md §30.3): kept beside the
     * version, the time and the address the payment already stores, with the version of the wording the button carried.
     *
     * @param  array<string, mixed>  $choices  the validated request of the payment, or the context of a card payment
     */
    public static function termsVia(FarmOrder $order, array $choices): void
    {
        if (($choices['terms_via'] ?? null) === 'maty') {
            $wording = is_string($choices['terms_version'] ?? null) && preg_match('/^[a-f0-9]{8}$/', $choices['terms_version']) ? $choices['terms_version'] : null;
            $order->forceFill(['terms_via' => 'maty', 'terms_wording' => $wording])->save();
        }
    }

    /**
     * Pay from credit and send to the queue. Delivery is chosen here, before the payment, because it changes the price.
     *
     * @param  array<string,mixed>|null  $address  where it goes: name, phone, country and either street/city/zip or point{id, name, country, carrier_id}
     * @param  float|null  $expectedTotal  what the customer saw; a different price (other printer, changed rates) is refused, never charged silently
     * @param  string|null  $currency  the currency the customer saw the price in; the account's own always wins
     *
     * @throws FarmRefusal|InsufficientCredit
     */
    public function pay(FarmOrder $order, FarmPrinterSlot $slot, string $delivery, ?array $address, bool $termsAccepted, ?string $ip, ?float $expectedTotal = null, ?string $note = null, ?int $secondSlotId = null, ?string $currency = null, ?array $changeSlotIds = null, ?array $partSlotIds = null): FarmOrder
    {
        // priced before the slice (docs/AN.md §27): paid straight from the choices, sliced after the payment
        $quoted = OrderService::quoting($order);
        if ($order->status !== FarmOrder::STATUS_SLICED && ! $quoted) {
            throw new FarmRefusal('not_ready');
        }
        if (! $termsAccepted) {
            throw new FarmRefusal('terms');
        }
        if (! in_array($delivery, $this->shipping->modes($order), true)) {
            throw new FarmRefusal('delivery');
        }
        // a closed farm still takes the payment of a price shown before the slice (Roman, 1 Dec 2026): the slice runs as
        // for any paid order and the print waits in the queue until the farm opens, as a sliced order paid meanwhile does
        // the estimate's grams before anything reads them: the parcel's weight, enough filament on the spool
        if ($quoted && $slot->printer && $slot->color?->material) {
            $this->orders->estimateInto($order, $slot->printer, $slot->color->material);
        }
        $currency = (string) ($order->user?->currency ?: $currency ?: $order->currency);
        // a country we send to, a pickup point that lies in it, an address a courier can find
        $destination = $this->shipping->destination($delivery, (array) $address, $order, $currency);
        if ($delivery === Shipping::POINT && $this->carrier->refusePoint(['id' => $destination['pickup_point_id'], 'carrier_id' => $destination['carrier_id']], $destination['country'], $this->shipping->parcelGrams($order) / 1000) !== null) {
            throw new FarmRefusal('delivery_point');
        }
        // the first colour as chosen – on the machine of the second or part spools when they sit elsewhere (the first
        // colour is in several machines; the page offered the second colours of all of them)
        // a giant statue prints in the colour chosen for it, every piece alike: spools named per part are not taken (docs/AW.md)
        if ($order->isGiant()) {
            $partSlotIds = null;
        }
        // a series of trophies (docs/AX.md §19): its pieces have their own colours and machines (TrophySeriesPrints), the order itself
        // prints nothing; the slot only names the colour the order page showed, no spool is checked for it
        $series = $order->isSeries();
        if ($series) {
            [$changeSlotIds, $secondSlotId, $partSlotIds] = [null, null, null];
            $slot->loadMissing(['color.material', 'printer']);
            $offer = $slot->color && $slot->printer ? ['slot' => $slot, 'color' => $slot->color, 'printer' => $slot->printer, 'enough' => true] : null;
        } else {
            $offer = $this->orders->machineFor($order, $slot, array_merge((array) $changeSlotIds, [$secondSlotId], array_values((array) $partSlotIds)));
        }
        if (! $offer) {
            throw new FarmRefusal('color_gone');
        }
        if (! $offer['enough']) {
            throw new FarmRefusal('filament_low');
        }
        // a design whose colours share a layer prints on one plate of a machine with a changer (its copies together on it,
        // docs/AL.md §10.13), or not at all
        if (! $series && $order->modelFile?->onePlateRequired() && ! $offer['printer']->changesSpools()) {
            throw new FarmRefusal('one_plate_needed');
        }
        // a painted 3MF in its colours prints on one plate of a machine with a changer (any number of copies), never by parts
        // (a map in its colours: on a tool changer alone, MapColours)
        if (! $series && $order->isByParts() && PaintedColors::painted($order->modelFile) && ! $offer['printer']->printsColoursOf($order->modelFile)) {
            throw new FarmRefusal('painted_one_plate');
        }

        // the spools of the changes, one per change of the design (bottom to top): the chosen spool itself or another one
        // of its machine; an older page names just the one second colour
        $ids = $changeSlotIds ?? ($secondSlotId ? [$secondSlotId] : []);
        $picked = [];
        $others = collect();
        if ($ids) {
            $wanted = array_values($order->wantedChanges());
            $others = $this->orders->secondColors($order, $offer['slot']);
            if (! $wanted) {
                throw new FarmRefusal('color_gone');
            }
            foreach ($wanted as $i => $change) {
                $id = (int) ($ids[$i] ?? 0);
                if (! $id) {
                    continue;
                }
                $slot = $id === (int) $offer['slot']->id ? $offer['slot'] : ($others->firstWhere('id', $id) ?? throw new FarmRefusal('color_gone'));
                $picked[] = ['z' => round((float) $change['z'], 3), 'slot_id' => (int) $slot->id, 'color_id' => (int) $slot->farm_color_id];
            }
            // as many colours as the machine that prints has spool positions (ColorLimit, docs/AL.md §19)
            $limit = $offer['printer']->colorLimit();
            if (count(array_unique(array_merge([(int) $offer['slot']->farm_color_id], array_column($picked, 'color_id')))) > $limit) {
                throw new FarmRefusal('too_many_colors', ['n' => $limit]);
            }
        }
        $second = $picked && $picked[0]['slot_id'] !== $offer['slot']->id ? $others->firstWhere('id', $picked[0]['slot_id']) : null;

        // an order printed by parts: every part takes the chosen spool itself or another spool of its machine; a spool of
        // another machine is refused (one_machine), not sliced for and found out after the payment
        $partPlates = $order->isByParts() ? $this->orders->partPlatesOn($offer['slot'], $order->partPlates(), (array) $partSlotIds, false) : null;

        // … and for the machine and kind that print it: the price the customer saw for this colour (OrderService::quoteFor)
        $quote = $quoted ? $this->orders->estimateInto($order, $offer['printer'], $offer['color']->material) : null;
        $price = $this->orders->priceFor($order, $offer['printer'], $delivery, $offer['color']->material, $destination['country'] ?? null, $currency) + ($quote ? ['quote' => $quote] : []);
        if ($expectedTotal !== null && abs($expectedTotal - $price['total']) > 0.009) {
            throw new FarmRefusal('price_changed', ['total' => Money::of($price['total'], $currency)->format()]);
        }

        // an order a discount code made free has no card to pay it: it needs an account to belong to (a guest's order
        // is given its account by the card payment, and there is none to be made here). Said before anything is held.
        if ($order->user_id === null && isset($price['coupon']) && (float) $price['total'] <= 0.004) {
            throw new FarmRefusal('free_needs_account');
        }

        $slicedFor = $order->farm_printer_id;
        $partSpoolsBefore = array_map('intval', array_column($order->partPlates(), 'slot_id'));
        DB::transaction(function () use ($order, $offer, $delivery, $destination, $ip, $price, $note, $second, $picked, $partPlates, $currency) {
            $order->fill([
                'farm_printer_id' => $offer['printer']->id, 'farm_printer_slot_id' => $offer['slot']->id, 'farm_color_id' => $offer['color']->id,
                'farm_material_id' => $offer['color']->farm_material_id,
                'second_slot_id' => $second?->id, 'second_color_id' => $second?->farm_color_id, 'color_changes' => $picked ?: null,
                'part_plates' => $partPlates ?? $order->part_plates,
                'delivery' => $delivery, 'shipping_address' => $destination, 'shipping_price' => $price['shipping'], 'currency' => $currency,
                // an order made from an inspiration page keeps the line that names the model and its author
                'note' => trim(implode("\n", array_filter([$order->catalog_model_id ? $order->catalogModel?->attribution() : null, $note]))) ?: null,
                'price' => $price, 'price_total' => $price['total'], 'royalty_czk' => $price['royalty_unit'] ?? null,
                'terms_version' => (string) $this->settings->get('terms_version'), 'terms_accepted_at' => now(), 'terms_ip' => $ip,
            ])->save();
            // nothing to hold for an order a code made free (the total is exactly what was held: 0); everything else as ever
            if (! isset($price['coupon']) || (float) $price['total'] > 0.004) {
                $this->wallet->hold($order);
            }
            // the use of a discount code is counted with the payment, in its transaction: the last use cannot be paid twice
            app(Coupons::class)->redeem($order, $price);
            $order->forceFill(['paid_at' => now(), 'number' => $this->nextNumber()])->save();
            $this->move($order, FarmOrder::STATUS_PAID, 'user', $order->user_id);
        });

        // the partner's commission, written once when the order is paid (credit and card both end here)
        Affiliates::safely(fn () => app(Affiliates::class)->onPaid($order->refresh()), 'commission');

        $wanted = PrintProfile::for($offer['printer'], $offer['color']->material, $offer['color'])->sliceFingerprint();
        // an order by parts was sliced for the spools it had: other spools for the parts mean other kinds, another
        // grouping of the parts, or a plate of several filaments where there were separate plates – sliced again
        $partsChanged = $order->isByParts() && array_map('intval', array_column($order->partPlates(), 'slot_id')) !== $partSpoolsBefore;
        // a tool changer slices the tool of the first colour and the tool changes into the file (PrepareFarmOrder::toolPlan,
        // docs/AM.md §12j): the spool in another tool or other changes than the file was sliced with mean another slice
        $toolChanged = $offer['printer']->isToolChanger() && ! $order->isByParts() && ! PrepareFarmOrder::sameToolPlan(PrepareFarmOrder::toolPlan($order->fresh(['slot'])), $order->slice_params['tool'] ?? null);
        $this->paying = $order->id;
        try {
            if ($order->isGiant()) {
                // its parts become orders of their own, sliced one after another; none prints before the operator's approval
                app(GiantPrints::class)->start($order);
                $situation = $order->isIndividual() ? 'individual' : 'approval';
            } elseif ($series) {
                // a series of trophies: every piece becomes an order of its own in its colours, sliced one after another
                // (TrophySeriesPrints); they print once the series is queued: at once, or after the operator's approval
                app(TrophySeriesPrints::class)->start($order);
                if ($order->isIndividual()) {
                    $situation = 'individual';
                } elseif ($this->settings->get('require_approval')) {
                    $situation = 'approval';
                } else {
                    $this->move($order, FarmOrder::STATUS_QUEUED, 'system');
                    $situation = 'queued';
                }
            } elseif ($quoted || $wanted !== ($order->slice_params['profile_fingerprint'] ?? null) || $offer['printer']->id !== $slicedFor || $partsChanged || $toolChanged) {
                // priced before the slice: sliced now, for the spool paid for. Or this spool (or this kind on this machine)
                // prints with other slicer settings than the order was sliced with, or sits in another machine: slice
                // again. Either way the paid order waits meanwhile and the price stays as quoted (PrepareFarmOrder::price)
                $order->forceFill(['status' => FarmOrder::STATUS_UPLOADED, 'stage' => 'slicing'])->save();
                $order->events()->create(['from' => FarmOrder::STATUS_PAID, 'to' => FarmOrder::STATUS_UPLOADED, 'actor' => 'system', 'note' => $quoted ? 'sliced after payment for '.$offer['printer']->key : ($offer['printer']->id !== $slicedFor ? 'reslice for '.$offer['printer']->key : ($partsChanged ? 'reslice for the spools of the parts' : ($toolChanged ? 'reslice for the tools' : 'reslice for the tuned profile')))]);
                PrepareFarmOrder::dispatch($order->id);
                $situation = $quoted ? 'slicing' : 'reslice';
            } elseif ($order->isIndividual()) {
                // the handover is agreed first: the operator gets the contact and starts the print by approving it
                $situation = 'individual';
            } elseif ($this->settings->get('require_approval')) {
                $situation = 'approval';   // the "paid" mail says so; no second mail about the approval
            } else {
                $this->move($order, FarmOrder::STATUS_QUEUED, 'system');
                $situation = 'queued';
            }
        } finally {
            $this->paying = null;
        }
        // a tile of a map in its colours: the map's tiles still waiting print from the same spools (MapTileOrders)
        if ($order->modelFile?->toolChangerOnly()) {
            app(MapTileOrders::class)->follow($order->refresh());
        }
        // one mail to the operator per payment: who, what, which spool, where it prints and when (or what it waits for)
        $this->adminPaid($order->refresh(), $situation);
        // the customer of a delivery to be agreed hears at once that we get in touch and start the print after that
        if ($order->isIndividual()) {
            $this->notifyCustomer($order, 'paid_individual');
        }

        return $order->refresh();
    }

    /**
     * The slice after the payment came out dearer than the price paid by more than the farm lets pass (config
     * farm.quote.hold_percent and hold_czk, docs/AN.md §27): the order stays paid and waits for the operator, who
     * approves it (it prints for the price paid) or cancels it (the money goes back). One mail says both prices.
     */
    public function priceHeld(FarmOrder $order): void
    {
        $this->adminPaid($order, 'hold');
    }

    /** Paid with a letter and the slice does not fit one (PrepareFarmOrder::holdForLetter): the order waits, one mail says so. */
    public function letterHeld(FarmOrder $order): void
    {
        $this->adminPaid($order, 'letter');
    }

    public function approve(FarmOrder $order, int $adminId): void
    {
        $order->forceFill(['approved_at' => now(), 'approved_by' => $adminId])->save();
        if ($order->status === FarmOrder::STATUS_PAID) {
            $this->move($order, FarmOrder::STATUS_QUEUED, 'admin', $adminId);
        }
    }

    /**
     * A card payment made for an order from its page has arrived (the webhook has just topped the credit up): the order
     * is paid with what the customer chose then. Whatever stops it (the price moved, the spool is gone, the order was
     * paid from credit meanwhile) leaves the money as credit and is written into the payment, so the page can say so.
     *
     * @return string "paid", or the reason it did not happen
     */
    public function payFromCard(Payment $payment): string
    {
        $context = (array) $payment->context;
        $order = $payment->order;
        if ($payment->purpose !== Payment::PURPOSE_ORDER || ! $order) {
            return 'no_order';
        }
        if (! empty($context['result'])) {
            return (string) $context['result'];   // the gateway said it twice
        }
        // the rest of a giant statue (docs/AW.md): no choices to pay with, only the credit that has arrived to hold
        if (! empty($context['rest'])) {
            return $this->payRestFromCard($payment);
        }
        try {
            if ($order->status !== FarmOrder::STATUS_SLICED && ! OrderService::quoting($order)) {
                throw new FarmRefusal('not_ready');
            }
            $slot = FarmPrinterSlot::find((int) ($context['slot'] ?? 0)) ?? throw new FarmRefusal('color_gone');
            $this->pay($order, $slot, (string) ($context['delivery'] ?? ''), isset($context['address']) ? (array) $context['address'] : null, true, $context['ip'] ?? null,
                isset($context['expected_total']) ? (float) $context['expected_total'] : null, $context['note'] ?? null, isset($context['second_slot']) ? (int) $context['second_slot'] : null,
                $context['currency'] ?? null, isset($context['change_slots']) ? array_map('intval', array_values((array) $context['change_slots'])) : null,
                isset($context['part_slots']) ? array_map('intval', (array) $context['part_slots']) : null);
            if (! empty($context['video_consent'])) {
                app(FarmVideos::class)->setConsent($order->refresh(), true);
            }
            self::termsVia($order, $context);
            $result = 'paid';
            // the bank confirmed the money and the order is paid: the conversion of our statistics (docs/AJ.md)
            Track::paidByCard($order->refresh());
        } catch (FarmRefusal $e) {
            $result = $e->reason;
            Log::warning('Card payment arrived but the order could not be paid', ['payment' => $payment->id, 'order' => $order->id, 'reason' => $result]);
        } catch (InsufficientCredit $e) {
            $result = 'credit';   // less arrived than the order costs now (another currency, a bigger price): the credit waits
            Log::warning('Card payment arrived but does not cover the order', ['payment' => $payment->id, 'order' => $order->id, 'missing' => $e->missing()]);
        }
        $payment->update(['context' => array_merge($context, ['result' => $result])]);

        return $result;
    }

    /**
     * The rest of a giant statue's price, after its deposit (docs/AW.md §E.4): held from credit (a second hold, so one capture covers
     * both and a cancellation gives both back), and written into the price (`giant.deposit.rest_paid_at`). The page asks for it with
     * the amount it showed; a different one is refused.
     *
     * @throws FarmRefusal|InsufficientCredit
     */
    public function payRest(FarmOrder $order, ?float $expected = null): FarmOrder
    {
        $rest = $order->restDue();
        if (! $order->isGiant() || $order->paid_at === null || $rest <= 0 || in_array($order->status, [FarmOrder::STATUS_CANCELLED, FarmOrder::STATUS_FAILED], true)) {
            throw new FarmRefusal('not_ready');
        }
        if ($expected !== null && abs($expected - $rest) > 0.009) {
            throw new FarmRefusal('price_changed', ['total' => Money::of($rest, (string) $order->currency)->format()]);
        }
        DB::transaction(function () use ($order, $rest) {
            $this->wallet->holdRest($order, $rest);
            $price = (array) $order->price;
            $price['giant']['deposit']['rest_paid_at'] = now()->toIso8601String();
            $order->forceFill(['price' => $price])->save();
            $order->events()->create(['from' => $order->status, 'to' => $order->status, 'actor' => 'user', 'actor_id' => $order->user_id, 'note' => 'rest paid: '.$rest.' '.$order->currency]);
        });

        return $order->refresh();
    }

    /** The card paid what the credit lacked for the rest of a giant statue: the rest is held from it. Returns "paid" or the reason it did not happen. */
    private function payRestFromCard(Payment $payment): string
    {
        $context = (array) $payment->context;
        try {
            $this->payRest($payment->order, null);
            $result = 'paid';
        } catch (FarmRefusal $e) {
            $result = $e->reason;
            Log::warning('Card payment of a rest arrived but it could not be paid', ['payment' => $payment->id, 'order' => $payment->farm_order_id, 'reason' => $result]);
        } catch (InsufficientCredit $e) {
            $result = 'credit';
            Log::warning('Card payment of a rest does not cover it', ['payment' => $payment->id, 'order' => $payment->farm_order_id, 'missing' => $e->missing()]);
        }
        $payment->update(['context' => array_merge($context, ['result' => $result])]);

        return $result;
    }

    /** @throws \DomainException when the move is not allowed from the current status */
    public function move(FarmOrder $order, string $to, string $actor, ?int $actorId = null, ?string $note = null): FarmOrder
    {
        if (! $order->canMoveTo($to) || ($order->status === FarmOrder::STATUS_SLICED && $to === FarmOrder::STATUS_QUEUED && ! $order->isFree())) {
            throw new \DomainException("Farm order {$order->id}: {$order->status} → {$to} is not allowed.");
        }
        $from = $order->status;
        $order->status = $to;
        match ($to) {
            FarmOrder::STATUS_QUEUED => $order->queued_at = now(),
            FarmOrder::STATUS_PRINTING => $order->started_at = now(),
            FarmOrder::STATUS_DONE => $order->finished_at = now(),
            FarmOrder::STATUS_HANDED_OVER => $order->handed_at = now(),
            default => null,
        };
        if (! in_array($to, [FarmOrder::STATUS_FAILED, FarmOrder::STATUS_STOPPED], true)) {
            $order->error = $order->error_detail = null;
        }
        $order->save();
        $order->events()->create(['from' => $from, 'to' => $to, 'actor' => $actor, 'actor_id' => $actorId, 'note' => $note ? mb_substr($note, 0, 500) : null]);

        match ($to) {
            FarmOrder::STATUS_QUEUED => $this->onQueued($order),
            FarmOrder::STATUS_DONE => $this->onDone($order),
            FarmOrder::STATUS_CANCELLED => $this->onStopped($order, cancelPrint: true),
            FarmOrder::STATUS_FAILED => $this->onStopped($order, cancelPrint: false),
            FarmOrder::STATUS_STOPPED => $this->onHalted($order),
            default => null,
        };
        if (in_array($to, self::NOTIFY, true) && $order->paid_at !== null) {
            $this->notifyCustomer($order);
        }
        $this->adminEvent($order, $to, $actor);
        // a giant statue (or a series of trophies) and its parts move together (App\Domain\Farm\GiantPrints)
        if ($order->isPiece()) {
            app(GiantPrints::class)->pieceMoved($order, $this);
        } elseif ($order->hasPieces()) {
            app(GiantPrints::class)->parentMoved($order, $this, $actor, $actorId);
        }

        return $order;
    }

    /**
     * Failure with a reason code the customer can read (`farm.error.<code>`). Works from any status that allows it.
     *
     * A paid print that ended on the printer unfinished (STOP_CODES, reported by the agent) does not fail: it stops
     * and waits for the operator (stop()), the money stays held. The one exception, off by default: the printer's own
     * failure before the first layer goes back to the queue once on its own (printsAgain): failed → queued, the money
     * stays held, the customer hears "we print it again". Everything else – a slice that failed, the operator's own
     * "failed", a test print – ends the order and gives the money back (to the card when it came from one, CardRefunds).
     */
    public function fail(FarmOrder $order, string $code, string $actor, ?int $actorId = null, ?string $detail = null): void
    {
        $again = $this->printsAgain($order, $code, $actor);
        if (! $again && $this->waitsForOperator($order, $code, $actor)) {
            $this->stop($order, $code, $actor, $actorId, $detail);

            return;
        }
        $order->forceFill(['error' => $code, 'error_detail' => $detail, 'stage' => null]);
        if (! $order->canMoveTo(FarmOrder::STATUS_FAILED)) {
            $order->save();

            return;
        }
        $this->reprinting = $again ? $order->id : null;
        try {
            $this->move($order, FarmOrder::STATUS_FAILED, $actor, $actorId, $code);   // keeps the error: only other targets clear it; the operator's mail goes from move()
            if ($again) {
                $order->forceFill(['reprints' => (int) $order->reprints + 1])->save();
                $this->move($order, FarmOrder::STATUS_QUEUED, 'system', null, 'automatic reprint '.$order->reprints.' after '.$code);
            }
        } finally {
            $this->reprinting = null;
        }
    }

    /**
     * A failure goes back to the queue on its own only when all of this holds: the farm's setting `auto_reprint_start`
     * is on (off by default) and the hard switch `farm.payments.auto_reprint` is not off; a customer's paid print, not
     * printed again yet; the printer itself failed it (AUTO_REPRINT_CODES, reported by the agent – never a stop by a
     * person, never the operator's "failed"); and the failed job laid nothing down yet (under AUTO_REPRINT_BELOW_PERCENT).
     * It then starts like any queued order: once the plate is confirmed as clear.
     */
    private function printsAgain(FarmOrder $order, string $code, string $actor): bool
    {
        return (bool) config('farm.payments.auto_reprint', true) && (bool) $this->settings->get('auto_reprint_start')
            && $actor === 'agent' && in_array($code, self::AUTO_REPRINT_CODES, true)
            && ($order->isPiece() || ($order->paid_at !== null && $order->kind === FarmOrder::KIND_PRINT))
            && (int) $order->reprints < self::AUTO_REPRINTS
            && ! $order->filesPruned()
            && in_array($order->status, [FarmOrder::STATUS_QUEUED, FarmOrder::STATUS_PRINTING], true)
            && (float) ($order->latestJob()?->progress ?? 0) < self::AUTO_REPRINT_BELOW_PERCENT;
    }

    /** A customer's paid print (or a part of a statue) that ended on the printer unfinished: it waits for the operator instead of failing. */
    private function waitsForOperator(FarmOrder $order, string $code, string $actor): bool
    {
        return $actor === 'agent' && in_array($code, self::STOP_CODES, true)
            && ($order->isPiece() || ($order->paid_at !== null && $order->kind === FarmOrder::KIND_PRINT))
            && $order->canMoveTo(FarmOrder::STATUS_STOPPED);
    }

    /**
     * The print stopped and the order waits for the operator's word ("Tisk zastaven, čeká na pokyn"): the money stays
     * held, the customer is told the truth (it does not print, we will decide), the operator is mailed, and nothing
     * starts it again – the queue only ever takes queued orders (Dispatcher). `$code` says why (STOP_CODES, or
     * `operator` when the admin stopped it by hand), `$detail` carries the printer's words.
     */
    public function stop(FarmOrder $order, string $code, string $actor, ?int $actorId = null, ?string $detail = null): void
    {
        $order->forceFill(['error' => $code, 'error_detail' => $detail, 'stage' => null]);
        if (! $order->canMoveTo(FarmOrder::STATUS_STOPPED)) {
            $order->save();

            return;
        }
        $this->move($order, FarmOrder::STATUS_STOPPED, $actor, $actorId, $code);   // keeps the reason, like a failure
    }

    /**
     * "Vytisknout znovu": the operator sends a stopped order back to the queue. The plate that stopped prints again
     * (FarmOrder::nextPlate), the money stays held, the customer hears "we print it again". It starts like any queued
     * order: at once when its printer is idle with the plate confirmed, else when it is.
     *
     * @throws \DomainException when the order is not stopped, or its G-code is gone
     */
    public function reprint(FarmOrder $order, int $adminId): FarmOrder
    {
        if (! $order->isStopped() || ! $order->canMoveTo(FarmOrder::STATUS_QUEUED)) {
            throw new \DomainException("Farm order {$order->id} cannot be printed again from {$order->status}.");
        }
        $order->forceFill(['reprints' => (int) $order->reprints + 1])->save();
        $this->reprinting = $order->id;
        try {
            return $this->move($order, FarmOrder::STATUS_QUEUED, 'admin', $adminId, 'reprint '.$order->reprints.' on the word of the operator');
        } finally {
            $this->reprinting = null;
        }
    }

    /**
     * A plate came off the printer finished. The last plate finishes the order; any other sends it back to the queue
     * for the next plate (the printer's plate is not clear until an operator says so, as after any print).
     */
    public function plateFinished(FarmOrder $order, string $actor, ?int $actorId = null): FarmOrder
    {
        $done = min((int) $order->plates, (int) $order->plates_done + 1);
        $order->forceFill(['plates_done' => $done])->save();
        if ($done < (int) $order->plates) {
            return $this->move($order, FarmOrder::STATUS_QUEUED, $actor, $actorId, "plate {$done}/{$order->plates} printed");
        }

        return $this->move($order, FarmOrder::STATUS_DONE, $actor, $actorId, $order->plates > 1 ? "plate {$done}/{$order->plates} printed" : null);
    }

    /**
     * Measured values after a print (from the agent or typed in by the operator): the calibration data. Estimated ones
     * (the printer gave no numbers, AgentService::ensureStats) are marked, so the mail says so and the statistics leave them out.
     */
    public function recordActuals(FarmOrder $order, ?int $minutes, ?float $grams, string $source, bool $estimated = false): void
    {
        $order->forceFill(array_filter(['actual_minutes' => $minutes, 'actual_grams' => $grams], fn ($v) => $v !== null) + ['actual_source' => $source, 'stats_estimated' => $estimated])->save();
    }

    private function onQueued(FarmOrder $order): void
    {
        if ($order->isGiant()) {
            return;   // its parts are taken by the machines as they get free
        }
        if ($order->isSeries()) {
            // a series of trophies prints nothing itself: its pieces sliced meanwhile wait in their machines' queues for it
            foreach ($order->pieces()->with('printer')->where('status', FarmOrder::STATUS_QUEUED)->get()->pluck('printer')->filter()->unique('id') as $printer) {
                app(Dispatcher::class)->kick($printer);
            }

            return;
        }
        if ($order->printer) {
            app(Dispatcher::class)->kick($order->printer);
            // a manual machine: a person must start the print. Said in the "paid" mail when the order is being paid right
            // now (and that mail goes out); on its own after an approval, a new slice or a return to the queue
            if (! $order->printer->isAgentDriven() && ! $order->isPiece() && ($this->paying !== $order->id || ! $this->settings->get('notify_paid'))) {
                $this->alertAdmin($this->t('manual', ['number' => $order->number, 'printer' => $order->printer->name]), $order, [...$this->orderLines($order), $this->t('line_manual_start')], 'printing');
            }
        }
    }

    private function onDone(FarmOrder $order): void
    {
        $this->wallet->capture($order);
        // the partner's commission becomes payable: the customer's money is final
        Affiliates::safely(fn () => app(Affiliates::class)->onDone($order), 'commission payable');
        // the same moment the customer's money becomes final, the designer of the printed model gets the reward
        $this->wallet->creditRoyalty($order);
        BuildFarmTimelapse::dispatch($order->id);
        if (! $order->hasPieces()) {
            // a statue's filament left the spools with its parts. What the order's finished jobs took has left already,
            // plate by plate (settleJob); the rest, and all of an order printed without an agent, leaves here: what
            // really went when we know it, else the estimate
            $total = (float) ($order->actual_grams ?? $order->est_grams ?? 0);
            $left = (float) $order->printJobs()->where('status', FarmPrintJob::STATUS_DONE)->sum('spool_grams');
            if ($total - $left > 0.05) {
                $this->takeFromSpools(self::spoolUse($order, $total - $left));
            }
        }
    }

    /** @param  array<int, float>  $use  slot id → grams */
    private function takeFromSpools(array $use): void
    {
        foreach ($use as $slotId => $used) {
            if ($slot = FarmPrinterSlot::find($slotId)) {
                $slot->update(['remaining_g' => max(0, round((float) $slot->remaining_g - $used, 1))]);
            }
        }
    }

    /**
     * A job that ended takes its filament from the spools at once, by what really went (AgentService::spoolGrams): a
     * finished plate whatever becomes of the rest of the order, and a print that stopped unfinished (failed, cancelled,
     * stopped by a person) as far as it got (Roman, 12 Dec 2026: "odečítat podle reálné spotřeby, i když se tisk
     * nepovede, ale něco se vytiskne"; he saw it with the maps, printed plate by plate). Once per job, kept with it
     * (spool_grams).
     */
    public function settleJob(FarmPrintJob $job): void
    {
        $order = $job->order;
        if (! $order || $job->spool_grams !== null || $order->hasPieces()) {
            return;
        }
        $grams = AgentService::spoolGrams($job, $order);
        $job->forceFill(['spool_grams' => $grams])->saveQuietly();
        $this->takeFromSpools(self::spoolUse($order, $grams, (int) $job->plate));
    }

    /**
     * What a finished order took from each spool: slot id → grams. A print in one colour takes all of it from its spool.
     * A print in several colours takes from every spool it printed with, in the proportion of the slice (part_plates'
     * grams), scaled to what the printer really used when it said so (Roman, 12 Dec 2026: the whole print left the first
     * colour's spool and the others never got lighter; the Kobra X's black read 0 g with the spool still on it).
     *
     * @return array<int, float>
     */
    public static function spoolUse(FarmOrder $order, ?float $total = null, ?int $plate = null): array
    {
        $total ??= (float) ($order->actual_grams ?? $order->est_grams ?? 0);
        if ($total <= 0) {
            return [];
        }
        // one plate of an order printed part by part (a job that stopped): only that part's spool
        if ($plate !== null && $order->isByParts() && ! $order->onePlate()) {
            $slot = (int) ($order->partPlates()[$plate - 1]['slot_id'] ?? $order->farm_printer_slot_id ?? 0);

            return $slot > 0 ? [$slot => round($total, 1)] : [];
        }
        $share = [];
        foreach ($order->partPlates() as $part) {
            $slot = (int) ($part['slot_id'] ?? 0);
            $grams = (float) ($part['grams'] ?? 0);
            if ($slot <= 0 || $grams <= 0) {
                continue;
            }
            // one plate in several filaments: the slice gives the grams of a filament, and parts that share a filament
            // (the figure and the name in one colour) repeat them. Parts on plates of their own add up.
            $share[$slot] = $order->onePlate() ? max($share[$slot] ?? 0.0, $grams) : ($share[$slot] ?? 0.0) + $grams;
        }
        $sum = array_sum($share);
        if ($sum <= 0) {
            return $order->farm_printer_slot_id ? [(int) $order->farm_printer_slot_id => round($total, 1)] : [];
        }

        return array_map(fn (float $grams) => round($grams / $sum * $total, 1), $share);
    }

    /**
     * The order stopped and waits (STATUS_STOPPED): its jobs are closed and the money is not touched. A job the printer
     * still runs (the admin stopped the order by hand) gets a cancel, so the machine really lets go; a start that has
     * not left yet is withdrawn.
     */
    private function onHalted(FarmOrder $order): void
    {
        foreach ($order->printJobs()->whereIn('status', FarmPrintJob::ACTIVE)->get() as $job) {
            if (in_array($job->status, [FarmPrintJob::STATUS_PRINTING, FarmPrintJob::STATUS_PAUSED, FarmPrintJob::STATUS_SENT, FarmPrintJob::STATUS_UNKNOWN], true) && $job->printer?->isAgentDriven()) {
                FarmCommand::create(['farm_printer_id' => $job->farm_printer_id, 'farm_print_job_id' => $job->id, 'type' => FarmCommand::TYPE_CANCEL]);
            }
            FarmCommand::where('farm_print_job_id', $job->id)->where('status', 'pending')->where('type', FarmCommand::TYPE_START)->update(['status' => 'failed', 'result' => 'order stopped']);
            $job->update(['status' => FarmPrintJob::STATUS_CANCELLED, 'finished_at' => now()]);
            $this->settleJob($job);
        }
    }

    private function onStopped(FarmOrder $order, bool $cancelPrint): void
    {
        $jobs = $order->printJobs()->whereIn('status', FarmPrintJob::ACTIVE)->get();
        // a cancelled print that already ran is paid for as far as it got: the handling fee in full, time and material
        // by the printed share (a failed print is the farm's problem and costs nothing)
        $progress = $cancelPrint ? (float) $jobs->whereIn('status', [FarmPrintJob::STATUS_PRINTING, FarmPrintJob::STATUS_PAUSED])->max('progress') : 0.0;
        if ($cancelPrint && $order->hasPieces()) {
            $progress = 100 * app(GiantPrints::class)->printedShare($order);   // its parts ran, not the order itself
        }
        $keep = $progress > 0 ? $this->shareOfPrice((array) $order->price, $progress / 100) : 0.0;
        // printed again on its own (fail()): the money stays held, only the print stops
        $back = $this->reprinting === $order->id ? 0.0
            : $this->wallet->giveBack($order, note: $keep > 0 ? __('farm.credit.partial', ['percent' => round($progress)]) : null, keep: $keep);
        if ($back > 0) {
            // what the card paid goes back to the card (the gateway is asked after the commit); credit stays credit
            app(CardRefunds::class)->afterGiveBack($order, $back, ! $cancelPrint ? PaymentRefund::REASON_PRINT_FAILED : ($keep > 0 ? PaymentRefund::REASON_CANCELLED_RUNNING : PaymentRefund::REASON_CANCELLED));
        }
        if ($this->reprinting !== $order->id) {
            // the money went back (all or the part not kept): the commission and the use of the code follow it
            Affiliates::safely(fn () => app(Affiliates::class)->sync($order), 'commission refund');
        }
        if ($keep > 0) {
            $order->forceFill(['price' => ['charged_on_cancel' => $keep, 'printed_percent' => round($progress, 1)] + (array) $order->price])->save();
            $order->events()->create(['from' => $order->status, 'to' => $order->status, 'actor' => 'system', 'note' => "kept {$keep} for {$progress} % printed"]);
        }
        foreach ($jobs as $job) {
            if ($cancelPrint && in_array($job->status, [FarmPrintJob::STATUS_PRINTING, FarmPrintJob::STATUS_PAUSED, FarmPrintJob::STATUS_SENT, FarmPrintJob::STATUS_UNKNOWN], true)) {
                FarmCommand::create(['farm_printer_id' => $job->farm_printer_id, 'farm_print_job_id' => $job->id, 'type' => FarmCommand::TYPE_CANCEL]);
            }
            FarmCommand::where('farm_print_job_id', $job->id)->where('status', 'pending')->where('type', FarmCommand::TYPE_START)->update(['status' => 'failed', 'result' => 'order stopped']);
            $job->update(['status' => $cancelPrint ? FarmPrintJob::STATUS_CANCELLED : FarmPrintJob::STATUS_FAILED, 'finished_at' => now()]);
            $this->settleJob($job);
        }
    }

    /** Fixed fee plus the printed share of time and material, with VAT, whole crowns (ten cents in euros); never above the print price. */
    public function shareOfPrice(array $price, float $share): float
    {
        if (! isset($price['fixed'], $price['time'], $price['material'], $price['print_total'])) {
            return 0.0;
        }
        $net = (float) $price['fixed'] + $share * ((float) $price['time'] + (float) $price['material']);
        // a statue from a photo (StatuePrice): its `fixed` line carries the price of the piece itself, not a fee of the order,
        // so only the order's own fee is kept whole and the rest goes by the printed share like the time and the material
        if (isset($price['statue'], $price['net'])) {
            $fee = min((float) $price['net'], (float) ($price['inputs']['fixed_fee'] ?? 0));
            $net = $fee + $share * ((float) $price['net'] - $fee);
        }
        $gross = $net * (1 + (float) ($price['inputs']['vat_percent'] ?? 0) / 100);
        // a discount code lowered the print price: the share kept is lowered in the same proportion (docs/AT.md)
        if (isset($price['print_before_discount']) && (float) $price['print_before_discount'] > 0) {
            $gross *= (float) $price['print_total'] / (float) $price['print_before_discount'];
        }
        $step = ($price['currency'] ?? Money::CZK) === Money::EUR ? 0.1 : 1.0;

        return min((float) $price['print_total'], PriceCalculator::roundUp($gross, $step));
    }

    /**
     * The finished print leaves as a parcel: announce it to the carrier, keep what it gave us, hand the order over
     * and tell the customer where to follow it. When the carrier refuses, nothing changes and the operator reads why.
     *
     * @throws ShippingFailed|\DomainException
     */
    public function ship(FarmOrder $order, int $adminId): FarmOrder
    {
        if ($order->status !== FarmOrder::STATUS_DONE || ! $order->canMoveTo(FarmOrder::STATUS_HANDED_OVER) || ! isset(Shipping::KINDS[$order->delivery])) {
            throw new \DomainException("Farm order {$order->id} is not a finished print waiting for a parcel.");
        }
        // asked twice (a double click, a retry after a timeout): the parcel that exists is the parcel
        if (! $order->packeta_packet_id) {
            $packet = $this->carrier->createPacket($order);
            $order->forceFill([
                'packeta_packet_id' => $packet->id, 'packeta_barcode' => $packet->barcode, 'tracking' => $packet->barcode,
                'packeta_consign_code' => $this->carrier->consignCode($packet->id),
                'tracking_url' => $this->carrier->trackingUrl($packet->barcode, $order->user?->locale), 'shipped_at' => now(),
            ])->save();
        }

        return $this->move($order, FarmOrder::STATUS_HANDED_OVER, 'admin', $adminId, 'parcel '.$order->packeta_barcode);
    }

    /**
     * The finished print was posted as an ordinary letter (Shipping::LETTER): nothing to announce, no number to follow. The
     * order is handed over, the customer is told it is on its way without tracking. Asked twice it is refused: it left already.
     *
     * @throws \DomainException
     */
    public function shipLetter(FarmOrder $order, int $adminId): FarmOrder
    {
        if ($order->status !== FarmOrder::STATUS_DONE || ! $order->isLetter()) {
            throw new \DomainException("Farm order {$order->id} is not a finished print waiting to be posted.");
        }
        $order->forceFill(['shipped_at' => now()])->save();

        return $this->move($order, FarmOrder::STATUS_HANDED_OVER, 'admin', $adminId, 'letter');
    }

    /**
     * A letter the print does not fit (the slice came out heavier, or it does not go into the envelope) leaves as a parcel to
     * the same address. What the customer paid stays: the farm bears the difference. A held order still waits to be approved.
     *
     * @throws \DomainException
     */
    public function letterToParcel(FarmOrder $order, int $adminId): FarmOrder
    {
        $to = (array) $order->shipping_address;
        $carrier = app(CarrierBook::class)->home((string) ($to['country'] ?? Shipping::LETTER_COUNTRY));
        if (! $order->isLetter() || $order->paid_at === null || $order->shipped_at !== null || $carrier === null
            || in_array($order->status, [FarmOrder::STATUS_HANDED_OVER, FarmOrder::STATUS_CANCELLED, FarmOrder::STATUS_FAILED], true)) {
            throw new \DomainException("Farm order {$order->id} cannot become a parcel.");
        }
        $order->forceFill(['delivery' => Shipping::HOME, 'shipping_address' => $to + ['carrier_id' => $carrier]])->save();
        $order->events()->create(['from' => $order->status, 'to' => $order->status, 'actor' => 'admin', 'actor_id' => $adminId, 'note' => 'letter → parcel']);

        return $order;
    }

    /**
     * A second parcel for an order that already left as one (Roman, 30 Nov 2026: the first was lost, came back, or a
     * replacement print goes out). The carrier is told the same parcel again, the order carries the new numbers (barcode,
     * Z-BOX code, tracking link, time), the first parcel stays in the order's history, and the customer gets the tracking
     * mail again with the new link. The status stays "handed over". When the carrier refuses, nothing changes.
     *
     * @throws ShippingFailed|\DomainException
     */
    public function reship(FarmOrder $order, int $adminId): FarmOrder
    {
        if ($order->status !== FarmOrder::STATUS_HANDED_OVER || ! $order->packeta_packet_id) {
            throw new \DomainException("Farm order {$order->id} has no parcel to make again.");
        }
        $first = $order->packeta_barcode;
        $packet = $this->carrier->createPacket($order);
        $order->forceFill([
            'packeta_packet_id' => $packet->id, 'packeta_barcode' => $packet->barcode, 'tracking' => $packet->barcode,
            'packeta_consign_code' => $this->carrier->consignCode($packet->id),
            'tracking_url' => $this->carrier->trackingUrl($packet->barcode, $order->user?->locale), 'shipped_at' => now(),
        ])->save();
        $order->events()->create(['from' => $order->status, 'to' => $order->status, 'actor' => 'admin', 'actor_id' => $adminId, 'note' => 'new parcel '.$packet->barcode.' instead of '.$first]);
        $this->notifyCustomer($order);

        return $order;
    }

    private function notifyCustomer(FarmOrder $order, ?string $text = null): void
    {
        $user = $order->user;
        if (! $user || ! $user->email || $user->notify_email === false) {
            return;
        }
        // printed again on its own: no "it failed", one "we print it again" when it is back in the queue
        if ($this->reprinting === $order->id && $order->status === FarmOrder::STATUS_FAILED) {
            return;
        }
        $status = $text ?? ($this->reprinting === $order->id && $order->status === FarmOrder::STATUS_QUEUED ? FarmOrderStatus::REPRINT : $order->status);
        try {
            Mail::to($user->email)->locale($user->locale ?: config('app.locale'))->queue(new FarmOrderStatus($order, $status));
        } catch (\Throwable $e) {
            Log::warning('Farm status mail failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * A mail to the operator (`admin_email`), queued like the customer's; nothing goes out without an address or when
     * the admin switched that kind off (`notify_paid` … `notify_problem` in the farm's settings). Only the mail's
     * failure is logged; the farm never stops for it.
     *
     * @param  string[]  $lines
     * @param  string  $kind  paid | printing | done | problem | paused | inquiry | partner (ADMIN_KINDS)
     * @param  string|null  $attachment  a JPEG to ride along (the camera's last picture)
     * @param  string|null  $url  where the mail's button leads when it is not an order (a request of the home page's router)
     * @param  bool  $always  a mail the operator has to act on (a delivery to agree): sent even with its kind switched off
     */
    public function alertAdmin(string $subject, ?FarmOrder $order = null, array $lines = [], string $kind = 'problem', ?string $attachment = null, ?string $url = null, bool $always = false): void
    {
        $to = (string) $this->settings->get('admin_email');
        if ($to === '' || (! $always && ! $this->settings->get('notify_'.$kind))) {
            return;
        }
        try {
            Mail::to($to)->queue(new FarmAdminAlert($subject, $lines, $url ?? ($order ? route('admin.farm.orders.show', $order) : route('admin.farm.printers')), $kind, $attachment));
        } catch (\Throwable $e) {
            Log::warning('Farm admin mail failed', ['error' => $e->getMessage()]);
        }
    }

    // ── the operator's mails about one order ─────────────────────────────────────────────────────────────────────

    /**
     * What a status change means for the operator. The status machine fires once per transition, so one event is one
     * mail: an agent reporting "printing" every few seconds moves the order only the first time (AgentService), and a
     * print of several plates says "printing" at its first plate and "done" after its last (plateFinished).
     */
    private function adminEvent(FarmOrder $order, string $to, string $actor): void
    {
        if ($order->isPiece()) {
            // a hundred parts would be two hundred mails: the operator hears about those that need a hand
            match ($to) {
                FarmOrder::STATUS_FAILED => $this->adminFailed($order),
                FarmOrder::STATUS_STOPPED => $this->adminStopped($order),
                default => null,
            };
        } elseif ($to === FarmOrder::STATUS_PRINTING && (int) $order->plates_done === 0 && $order->printer?->isAgentDriven()) {
            $this->adminPrinting($order);      // a manual machine was started by the operator: nothing to tell
        } elseif ($to === FarmOrder::STATUS_DONE) {
            $this->adminDone($order);
        } elseif ($to === FarmOrder::STATUS_FAILED && $order->paid_at !== null) {
            $this->adminFailed($order);
        } elseif ($to === FarmOrder::STATUS_STOPPED) {
            $this->adminStopped($order);
        } elseif ($to === FarmOrder::STATUS_CANCELLED && $actor === 'user' && $order->paid_at !== null) {
            $this->adminCancelled($order);
        }
    }

    /** @param string $situation queued | approval | individual | reslice | slicing | hold | letter – what happened to the order right after the payment (hold, letter: after its slice) */
    private function adminPaid(FarmOrder $order, string $situation): void
    {
        $lines = $this->orderLines($order);
        $lines[] = $this->t('line_copies', ['n' => $order->copies]).($order->plates > 1 ? ', '.$this->t('line_plates', ['n' => $order->plates]) : '');
        if ($total = $order->total()) {
            $lines[] = $this->t('line_price', ['total' => $total->format()]);
        }
        $lines[] = $this->t('line_delivery', ['how' => $this->deliveryText($order)]);
        if ($order->isIndividual()) {
            $a = (array) $order->shipping_address;
            $lines[] = $this->t('line_contact', ['phone' => (string) ($a['phone'] ?? '—'), 'email' => (string) ($a['email'] ?? $order->user?->email ?? '—')]);
            $lines[] = $this->t('line_individual_todo');
        }
        if ($order->note) {
            $lines[] = $this->t('line_note', ['note' => mb_substr($order->note, 0, 300)]);
        }
        $lines[] = $this->queueLine($order, $situation);
        if ($situation === 'queued' && $order->printer && ! $order->printer->isAgentDriven()) {
            $lines[] = $this->t('line_manual_start');
        }
        $subject = match ($situation) {
            'approval' => $this->t('paid_approval', ['number' => $order->number]),
            'individual' => $this->t('paid_individual', ['number' => $order->number]),
            'reslice' => $this->t('paid_reslice', ['number' => $order->number, 'printer' => (string) $order->printer?->name]),
            'slicing' => $this->t('paid_slicing', ['number' => $order->number, 'printer' => (string) $order->printer?->name]),
            'hold' => $this->t('paid_hold', ['number' => $order->number]),
            'letter' => $this->t('paid_letter', ['number' => $order->number]),
            default => $this->t('paid', ['number' => $order->number]),
        };
        // a delivery to agree and a price to judge are the operator's task: their mail goes out even with the "paid" mails switched off
        $this->alertAdmin($subject, $order, $lines, 'paid', always: $order->isIndividual() || in_array($situation, ['hold', 'letter'], true));
    }

    private function adminPrinting(FarmOrder $order): void
    {
        $lines = $this->orderLines($order);
        if ($order->plates > 1) {
            $lines[] = ucfirst($this->t('line_plate', ['n' => $order->nextPlate(), 'of' => $order->plates]));
        }
        if ($e = app(Dispatcher::class)->estimate($order, $this->settings)) {
            $lines[] = $this->t('line_finish', ['in' => self::duration($e['finish_in']), 'at' => $this->clock(now()->addMinutes($e['finish_in']))]);
        }
        $this->alertAdmin($this->t('printing', ['number' => $order->number, 'printer' => (string) $order->printer?->name]), $order, $lines, 'printing');
    }

    private function adminDone(FarmOrder $order): void
    {
        $minutes = (int) ($order->actual_minutes ?? $order->est_minutes ?? 0);
        $lines = $this->orderLines($order);
        $lines[] = $this->t('line_duration', ['duration' => self::duration($minutes)]).($order->actual_minutes === null || $order->stats_estimated ? ' '.$this->t('estimated') : '');
        if ($grams = $order->actual_grams ?? $order->est_grams) {
            $lines[] = $this->t('line_filament', ['grams' => round((float) $grams)]).($order->actual_grams === null || $order->stats_estimated ? ' '.$this->t('estimated') : '');
        }
        $lines[] = match (true) {
            $order->isTest() => $this->t('line_next_test'),
            $order->isLetter() => $this->t('line_next_letter', ['where' => $this->deliveryText($order)]),
            $order->isParcel() => $this->t('line_next_parcel', ['where' => $this->deliveryText($order)]),
            $order->isIndividual() => $this->t('line_next_individual', ['phone' => (string) ($order->shipping_address['phone'] ?? '—'), 'email' => (string) ($order->shipping_address['email'] ?? $order->user?->email ?? '—')]),
            default => $this->t('line_next_pickup'),
        };
        $snapshot = $this->snapshotFor($order);
        if ($snapshot) {
            $lines[] = $this->t('line_snapshot');
        }
        $this->alertAdmin($this->t('done', ['number' => $order->number, 'printer' => (string) $order->printer?->name, 'duration' => self::duration($minutes)]), $order, $lines, 'done', $snapshot);
    }

    private function adminFailed(FarmOrder $order): void
    {
        $code = (string) ($order->error ?: 'failed');
        $what = Lang::has('farm.admin.mail.reason.'.$code, 'cs') ? $this->t('reason.'.$code) : (Lang::has('farm.error.'.$code, 'cs') ? Lang::get('farm.error.'.$code, [], 'cs') : $code);
        $job = $order->latestJob();
        $lines = $this->orderLines($order);
        $lines[] = $this->t('line_what', ['what' => trim($what.' '.($order->error_detail ? '('.$order->error_detail.')' : ''))]);
        if ($job) {
            $where = ($order->printer?->name ?? '—').($order->plates > 1 ? ', '.$this->t('line_plate', ['n' => $job->plate, 'of' => $order->plates]) : '').', '.$this->t('line_progress', ['percent' => round((float) $job->progress)]);
            $lines[] = $this->t('line_where', ['where' => $where]);
        }
        // printed again on its own, or the money goes back (to the card when it came from one)
        $lines[] = $order->isPiece() ? $this->t('line_next_piece') : ($this->reprinting === $order->id ? $this->t('line_next_reprint', ['n' => (int) $order->reprints + 1])
            : (app(CardRefunds::class)->goesToCard($order) ? Lang::get('farm.refund.admin.line_next_failed_card', [], 'cs') : $this->t('line_next_failed')));
        $this->alertAdmin($this->t('failed', ['number' => $order->number, 'reason' => $code]), $order, $lines, 'problem');
    }

    /** The print stopped and the order waits for the operator: why, where it got to, and that nothing starts by itself. */
    private function adminStopped(FarmOrder $order): void
    {
        $code = (string) ($order->error ?: 'print_cancelled');
        $what = Lang::has('farm.admin.mail.reason.'.$code, 'cs') ? $this->t('reason.'.$code) : $code;
        $job = $order->latestJob();
        $lines = $this->orderLines($order);
        $lines[] = $this->t('line_what', ['what' => trim($what.' '.($order->error_detail ? '('.$order->error_detail.')' : ''))]);
        if ($job) {
            $where = ($order->printer?->name ?? '—').($order->plates > 1 ? ', '.$this->t('line_plate', ['n' => $job->plate, 'of' => $order->plates]) : '').', '.$this->t('line_progress', ['percent' => round((float) $job->progress)]);
            $lines[] = $this->t('line_where', ['where' => $where]);
        }
        $lines[] = Lang::get('farm.admin.mail.line_next_stopped', [], 'cs');
        $this->alertAdmin(Lang::get('farm.admin.mail.stopped', ['number' => $order->number], 'cs'), $order, $lines, 'problem');
    }

    private function adminCancelled(FarmOrder $order): void
    {
        $price = (array) $order->price;
        $kept = (float) ($price['charged_on_cancel'] ?? 0);
        $percent = (float) ($price['printed_percent'] ?? 0);
        $currency = (string) ($order->currency ?: Money::CZK);
        $lines = $this->orderLines($order);
        $lines[] = $this->t('line_when', ['time' => $this->clock(now(), 'j. n. Y H:i')]);
        $lines[] = $this->t('line_refund', ['amount' => Money::of(max(0.0, (float) $order->price_total - $kept), $currency)->format()]);
        if ($kept > 0) {
            $lines[] = $this->t('line_kept', ['amount' => Money::of($kept, $currency)->format(), 'percent' => round($percent)]);
        }
        $lines[] = $percent > 0 || $order->started_at ? $this->t('line_printed_yes', ['percent' => round($percent)]) : $this->t('line_printed_no');
        $this->alertAdmin($this->t('cancelled', ['number' => $order->number]), $order, $lines, 'problem');
    }

    /**
     * Who, what, which spools, which machine: the lines every mail about an order starts with.
     *
     * @return list<string>
     */
    public function orderLines(FarmOrder $order): array
    {
        $user = $order->isPiece() ? $order->parent?->user : $order->user;
        $who = trim(($user?->name ? $user->name.' ' : '').($user?->email ? '('.$user->email.')' : '')) ?: $this->t('guest');
        $file = $order->modelFile;
        $name = (string) ($file?->original_name ?: '—');
        $lines = [
            $this->t('line_customer', ['who' => $who]),
            $file && $file->origin === 'tool' ? $this->t('line_model_tool', ['name' => $name, 'tool' => $file->kind()]) : $this->t('line_model', ['name' => $name]),
        ];
        if ($order->isPiece()) {
            // a piece of a series of trophies is named by its line ("Jan Novák; 1. místo"), a part of a statue by its part
            $part = $order->isSeriesPiece() ? TrophySeriesPrints::line((array) $order->series) : OrderService::partLabel($file, $order->piecePart());
            $lines[] = $this->t($order->isSeriesPiece() ? 'line_series_piece' : 'line_piece', ['n' => (int) $order->piece, 'of' => (int) $order->parent?->plates, 'part' => $part, 'number' => (string) $order->parent?->number]);
        }
        if ($spools = $order->spoolText() ?: (string) $order->color?->name) {
            $lines[] = $this->t('line_spools', ['spools' => $spools]);
        }
        if ($printer = $order->printer) {
            $lines[] = $this->t('line_printer', ['printer' => $printer->name.' ('.$printer->shortCode().')', 'mode' => $this->t($printer->isAgentDriven() ? 'line_mode_agent' : 'line_mode_manual')]);
        }

        return $lines;
    }

    /** When the order starts and ends, as the queue sees it right after the payment. */
    private function queueLine(FarmOrder $order, string $situation): string
    {
        if ($situation === 'reslice') {
            return $this->t('line_queue_reslice', ['printer' => (string) $order->printer?->name]);
        }
        if ($situation === 'slicing') {
            return $this->t('line_queue_slicing', ['printer' => (string) $order->printer?->name]);
        }
        if ($situation === 'hold') {
            $hold = (array) ($order->price['hold'] ?? []);
            $currency = (string) ($order->currency ?: Money::CZK);

            return $this->t('line_queue_hold', ['sliced' => Money::of((float) ($hold['sliced'] ?? 0), $currency)->format(), 'quoted' => Money::of((float) ($hold['quoted'] ?? 0), $currency)->format()]);
        }
        if ($situation === 'letter') {
            return $this->t('line_queue_letter', ['grams' => (string) ($order->price['hold_letter']['grams'] ?? '?'), 'max' => (string) $this->shipping->letter()['max_g']]);
        }
        if ($situation === 'approval') {
            return $this->t('line_queue_approval');
        }
        if ($situation === 'individual') {
            return $this->t('line_queue_individual');
        }
        if (FarmState::holds($order)) {
            return Lang::get(FarmState::isClosed() ? 'farm.state.admin.line_queue_closed' : 'farm.state.admin.line_queue_pause', [], 'cs');
        }
        if ($order->printer && ! $order->printer->isAgentDriven()) {
            return $this->t('line_queue_manual');
        }
        $e = app(Dispatcher::class)->estimate($order, $this->settings);
        if (! $e) {
            return $this->t('line_queue_unknown');
        }
        $finish = self::duration($e['finish_in']);

        return match ($e['blocked']) {
            'offline' => $this->t('line_queue_offline', ['finish' => $finish]),
            'plate' => $this->t('line_queue_plate', ['finish' => $finish]),
            default => $e['start_in'] <= 0 ? $this->t('line_queue_now', ['finish' => $finish]) : $this->t('line_queue_wait', ['start' => self::duration($e['start_in']), 'n' => $e['ahead'], 'finish' => $finish]),
        };
    }

    /** "Výdejní místo: Z-BOX Praha 4 (CZ)", "Doručení domů: Dlouhá 1, Praha, 110 00 (CZ)", "Osobní odběr". */
    private function deliveryText(FarmOrder $order): string
    {
        $a = (array) $order->shipping_address;
        $label = Lang::get('farm.delivery.'.$order->delivery, [], 'cs');
        $place = match ($order->delivery) {
            Shipping::POINT => (string) ($a['pickup_point_name'] ?? ''),
            Shipping::HOME, Shipping::LETTER => implode(', ', array_filter([$a['street'] ?? null, $a['city'] ?? null, $a['zip'] ?? null])),
            default => '',
        };
        $place = trim($place.(! empty($a['country']) ? ' ('.$a['country'].')' : ''));

        return $place !== '' ? $label.': '.$place : $label;
    }

    /**
     * The camera's last picture of this print as a file to attach: as it is up to SNAPSHOT_MAX_BYTES, else shrunk to
     * 1280 px beside it, else nothing (the mail says so by leaving the line out).
     */
    private function snapshotFor(FarmOrder $order): ?string
    {
        $job = $order->printJobs()->reorder()->whereNotNull('snapshot_path')->latest('id')->first();
        $disk = Storage::disk(config('farm.disk'));
        if (! $job || ! $disk->exists($job->snapshot_path)) {
            return null;
        }
        $path = $disk->path($job->snapshot_path);
        if (filesize($path) <= self::SNAPSHOT_MAX_BYTES) {
            return $path;
        }
        if (! function_exists('imagecreatefromjpeg') || ! ($img = @imagecreatefromjpeg($path))) {
            return null;
        }
        $width = imagesx($img);
        if ($width > 1280) {
            $img = imagescale($img, 1280) ?: $img;
        }
        $small = $disk->path($order->dir().'/snapshot_mail.jpg');
        imagejpeg($img, $small, 70);
        imagedestroy($img);

        return is_file($small) && filesize($small) <= self::SNAPSHOT_MAX_BYTES ? $small : null;
    }

    /** The operator reads Czech whatever the customer's language was when the event happened. */
    private function t(string $key, array $replace = []): string
    {
        return Lang::get('farm.admin.mail.'.$key, $replace, 'cs');
    }

    /** A time as the operator's clock shows it (the app runs in UTC). */
    private function clock(\DateTimeInterface $at, string $format = 'H:i'): string
    {
        return Carbon::instance($at)->setTimezone((string) config('farm.operator_timezone', 'Europe/Prague'))->format($format);
    }

    /** "1 h 47 min", "12 min". */
    public static function duration(int $minutes): string
    {
        $minutes = max(0, $minutes);

        return $minutes >= 60 ? intdiv($minutes, 60).' h '.($minutes % 60).' min' : $minutes.' min';
    }

    /** F26-000123: year + running number. */
    private function nextNumber(): string
    {
        $prefix = 'F'.now()->format('y').'-';
        $last = FarmOrder::where('number', 'like', $prefix.'%')->lockForUpdate()->max('number');

        return $prefix.str_pad((string) ((int) substr((string) $last, strlen($prefix)) + 1), 6, '0', STR_PAD_LEFT);
    }
}
