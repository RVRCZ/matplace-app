<?php

namespace App\Domain\Tools;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\GuestCheckout;
use App\Domain\Farm\OrderFlow;
use App\Domain\Farm\OrderService;
use App\Http\Controllers\Farm\OrderController;
use App\Mail\GiantInquiryMail;
use App\Models\AnonymousSession;
use App\Models\FarmOrder;
use App\Models\GiantInquiry;
use App\Models\ModelFile;
use App\Models\User;
use App\Support\Currency;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * A giant statue whose whole calculated price is above the setting `giant_inquiry_from` (CZK) is never priced on the page and never
 * ordered straight (Roman, 5 Dec 2026): the visitor sends an inquiry, the operator sends an offer made of the calculated price, by e-mail,
 * 60 % in advance, the rest before shipping or at pickup; the deposit covers the farm when the statue is not taken. The offer is an ordinary farm
 * order of the cut file (OrderService::create), its link signed like a guest's order (GuestCheckout::orderLink).
 */
final class GiantInquiries
{
    public function __construct(private readonly FarmSettings $settings, private readonly GiantStatue $giant) {}

    /** The line in CZK above which a statue is an inquiry; 0 = never. */
    public function threshold(): float
    {
        return max(0.0, (float) $this->settings->get('giant_inquiry_from'));
    }

    /** A whole price (in its currency) that makes the statue an inquiry. */
    public function asks(float $total, ?string $currency = Money::CZK): bool
    {
        $line = $this->threshold();

        return $line > 0 && self::czk($total, $currency) > $line;
    }

    public static function czk(float $amount, ?string $currency): float
    {
        return ($currency ?: Money::CZK) === Money::CZK ? $amount : round($amount * Money::rate(), 2);
    }

    /**
     * The page's price block of a statue that is an inquiry: everything but the money (the days, the pieces, the weight, the shipping
     * stay), and `inquiry` true. A range is an inquiry as soon as its upper end is.
     *
     * @param  array<string, mixed>|null  $price  GiantStatue::range or GiantStatue::quote
     * @return array<string, mixed>|null
     */
    public function shown(?array $price): ?array
    {
        if ($price === null) {
            return null;
        }
        $total = is_array($price['total'] ?? null) ? (float) max($price['total']) : (float) ($price['total'] ?? 0);
        if (! $this->asks($total, (string) ($price['currency'] ?? Money::CZK))) {
            return $price + ['inquiry' => false];
        }
        unset($price['total'], $price['deposit']);

        return $price + ['inquiry' => true];
    }

    /** The calculated price of a cut file (GiantStatue::quote), in CZK; null when the farm cannot name one. */
    public function calculated(ModelFile $cut, ?User $user, ?AnonymousSession $session, ?string $material): ?float
    {
        $q = $this->giant->quote($cut, $user, $session, $material);

        return $q ? self::czk((float) $q['total'], (string) $q['currency']) : null;
    }

    /**
     * The visitor's inquiry: kept, the operator told (always, it is their task), the visitor told it arrived.
     *
     * @param  array{email: string, name?: ?string, phone?: ?string, note?: ?string, material?: ?string}  $data
     */
    public function create(ModelFile $cut, array $data, ?User $user, ?AnonymousSession $session, ?float $calcCzk): GiantInquiry
    {
        $inquiry = GiantInquiry::create([
            'model_file_id' => $cut->id, 'user_id' => $user?->id, 'anonymous_session_id' => $user ? null : $session?->id,
            'email' => strtolower(trim($data['email'])), 'name' => self::clean($data['name'] ?? null, 120), 'phone' => self::clean($data['phone'] ?? null, 40),
            'note' => self::clean($data['note'] ?? null, 2000), 'material' => self::clean($data['material'] ?? null, 40),
            'locale' => app()->getLocale(), 'currency' => Currency::current($user), 'calc_czk' => $calcCzk,
            'status' => GiantInquiry::STATUS_NEW,
        ]);
        $height = $cut->tool_params['height_cm'] ?? null;
        app(OrderFlow::class)->alertAdmin('Poptávka velké sochy'.($height ? ' '.$height.' cm' : '').' – '.$inquiry->email, null, array_values(array_filter([
            'E-mail: '.$inquiry->email,
            $inquiry->name ? 'Jméno: '.$inquiry->name : null,
            $inquiry->phone ? 'Telefon: '.$inquiry->phone : null,
            $height ? 'Výška: '.$height.' cm, dílů: '.count(ModelEditor::partsOf($cut)) : null,
            $calcCzk !== null ? 'Kalkulační cena: '.Money::czk($calcCzk)->format() : 'Kalkulační cena: farma ji teď neumí spočítat',
            $inquiry->note ? 'Poznámka: '.$inquiry->note : null,
            'Nabídku pošlete jedním tlačítkem v adminu (Velké sochy → Poptávky).',
        ])), 'paid', url: route('admin.farm.giant.inquiries'), always: true);
        $this->mail($inquiry, 'received');

        return $inquiry;
    }

    /**
     * The offer: an order of the cut file for the inquirer (their account, or the session the inquiry came from), the calculated price on
     * it, and the e-mail with the price, the 60/40 terms and the link to pay the deposit. Sent once; again it only sends the mail again.
     *
     * @throws \DomainException when the farm cannot price the statue now
     */
    public function offer(GiantInquiry $inquiry, int $adminId): FarmOrder
    {
        if ($inquiry->order) {
            $this->mail($inquiry, 'offer');

            return $inquiry->order;
        }
        $file = $inquiry->modelFile ?? throw new \DomainException('The cut file is gone.');
        $user = $inquiry->user;
        $session = $user ? null : $inquiry->anonymousSession;
        $quote = $this->giant->quote($file, $user, $session, $inquiry->material);
        if (! $quote) {
            throw new \DomainException('The farm cannot price this statue now (no machine or no material loaded).');
        }
        $pick = app(OrderController::class)->preselect($file, 'standard', $inquiry->material, []);
        $order = DB::transaction(function () use ($inquiry, $file, $user, $session, $pick, $adminId) {
            $order = app(OrderService::class)->create($user, $file, 'standard', 'standard', null, 1, 1.0, $pick['color'], 'auto', null, null, null,
                null, null, $inquiry->material, null, $session);
            $inquiry->forceFill(['status' => GiantInquiry::STATUS_OFFERED, 'farm_order_id' => $order->id, 'offered_at' => now(), 'offered_by' => $adminId])->save();
            $order->events()->create(['from' => $order->status, 'to' => $order->status, 'actor' => 'admin', 'actor_id' => $adminId, 'note' => 'offer of giant inquiry '.$inquiry->id]);

            return $order;
        });
        $this->mail($inquiry->setRelation('order', $order), 'offer', $quote);

        return $order;
    }

    /** The inquirer's mail in their language: `received` or `offer` (with the quote the offer was made of). */
    private function mail(GiantInquiry $inquiry, string $kind, ?array $quote = null): void
    {
        try {
            if ($kind === 'offer' && $quote === null) {
                $quote = $this->giant->quote($inquiry->modelFile, $inquiry->user, $inquiry->user ? null : $inquiry->anonymousSession, $inquiry->material);
            }
            $link = $inquiry->order ? GuestCheckout::orderLink($inquiry->order) : null;
            Mail::to($inquiry->email)->locale($inquiry->locale ?: config('app.locale'))->queue(new GiantInquiryMail($inquiry, $kind, $quote, $link));
        } catch (\Throwable $e) {
            Log::warning('Giant inquiry mail failed', ['inquiry' => $inquiry->id, 'kind' => $kind, 'error' => $e->getMessage()]);
        }
    }

    private static function clean(?string $text, int $max): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
