<?php

namespace App\Domain\Intake;

use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\FarmState;
use App\Domain\Farm\PriceCalculator;
use App\Domain\Farm\ProductPrice;
use App\Domain\Farm\Shipping;
use App\Domain\Farm\StatuePrice;
use App\Domain\Tools\ToolPhotos;
use App\Domain\Tools\ToolVisibility;
use App\Models\User;
use App\Support\Currency;
use App\Support\Money;
use App\Support\NextStep;
use App\Support\ToolSeo;
use Carbon\Carbon;
use Illuminate\Support\Facades\Lang;

/**
 * What the home page's router shows besides the form (TODO #78, docs/AN.md §22): the gift cards, the Christmas
 * deadline and the reply time from the farm's settings, the farm's photographed prints. The dates and the hours are
 * the operator's to change at /admin/farm/settings, not the code's.
 */
final class IntakePage
{
    /**
     * The gift cards of the first screen when the admin says nothing, in the order of the page: keys of config/tools.php.
     * Roman, 17 Nov 2026: the map and the earrings out, the QR code and the headband in; 26 Dec 2026: the page about
     * models from AI chats (self::AI_MODEL, a page and not a tool) in the place of the cake topper.
     */
    public const GIFTS = ['figure', 'pet', 'charm', 'medallion', 'qr', self::AI_MODEL, 'coaster', 'headband'];

    /** The card that leads to the page "Tisk modelu z AI" (PageController), not to a tool. */
    public const AI_MODEL = 'ai_model';

    /** How many gift cards the first screen shows. */
    public const GIFTS_SHOWN = 8;

    /**
     * The tools of the gift cards: what the admin switched on for the home page at /admin/tools comes first, what was
     * switched off there is left out, the rest is the list above (until 17 Nov 2026 the cards were that list alone and
     * the admin's switch moved only the block further down the page: "nejde mi z adminu měnit nástroje na homepage").
     *
     * @return list<string>
     */
    public static function giftKeys(): array
    {
        $chosen = array_values(array_filter(array_keys((array) config('tools')), fn (string $tool) => ToolVisibility::chosenForHome($tool)));

        return array_slice(array_values(array_filter(array_unique([...$chosen, ...self::GIFTS]), fn (string $tool) => ! ToolVisibility::refusedForHome($tool))), 0, self::GIFTS_SHOWN);
    }

    /** The tools that need the generator of shapes from a photo (no generator, no card). */
    private const GENERATED = ['figure', 'pet'];

    /** The three examples on the shop front respect the admin's home exclusions, even outside the gift grid. */
    public static function showcase(bool $generator): array
    {
        if (NextStep::mode() !== NextStep::FARM) {
            return [];
        }

        $tools = [];
        foreach (['pet', 'figure', 'part', 'qr'] as $key) {
            if (! ToolVisibility::isPublic($key) || ToolVisibility::refusedForHome($key)) {
                continue;
            }
            if (in_array($key, self::GENERATED, true) && (! $generator || isset($tools['pet']))) {
                continue;
            }
            $tools[$key] = ToolSeo::url($key);
        }

        return $tools;
    }

    /** A custom model has a known price only once it has geometry. Keep both starting sizes and the shipping hint. */
    public static function statueExamples(): array
    {
        $shipping = app(Shipping::class)->cheapestHome(Currency::current());
        if (ProductPrice::enabled()) {
            return array_fill_keys([100, 120], ['price' => null, 'delivery' => $shipping?->format(), 'total' => null]);
        }
        $tiers = app(StatuePrice::class)->tiers();
        $sizes = [];
        foreach ([100, 120] as $mm) {
            foreach ($tiers as [$limit, $czk]) {
                if ($mm <= $limit) {
                    $price = Money::price($czk);
                    $sizes[$mm] = [
                        'price' => $price->format(),
                        'delivery' => $shipping?->format(),
                        'total' => $shipping ? $price->plus($shipping)->format() : null,
                    ];
                    break;
                }
            }
        }

        return $sizes;
    }

    /** Hours within which a person answers a request of the router (the farm's setting). */
    public static function hours(): int
    {
        return max(1, (int) app(FarmSettings::class)->get('intake_reply_hours'));
    }

    /**
     * The gift cards: the tools a visitor may open, with their picture, name and the price they start from when a real
     * calculation of the farm gave one (config/site.php example_items, in crowns only); no number is made up.
     *
     * @return list<array{key: string, url: string, title: string, from: ?string}>
     */
    public static function gifts(?User $user, bool $generator): array
    {
        $out = [];
        foreach (self::giftKeys() as $key) {
            if ($key === self::AI_MODEL) {
                $out[] = ['key' => $key, 'url' => route('pages.ai_model'), 'title' => __('footer.ai_model'), 'from' => null];

                continue;
            }
            if (! config('tools.'.$key) || ! ToolVisibility::canOpen($user, $key) || (in_array($key, self::GENERATED, true) && ! $generator)) {
                continue;
            }
            // a card's own short name where one was written, else the name of the tool's page
            $out[] = ['key' => $key, 'url' => ToolSeo::url($key), 'title' => Lang::has('router.gift.'.$key) ? __('router.gift.'.$key) : __('tools.'.$key.'.title'), 'from' => self::fromPrice($key)];
        }

        return $out;
    }

    /**
     * The first active statue tier or the cheapest priced example of the tool (a real calculation), in crowns; null elsewhere, without
     * one, or when an example of the tool has no price (a smaller piece may cost less than the priced ones).
     */
    public static function fromPrice(string $tool): ?string
    {
        if (Currency::current() !== Money::CZK) {
            return null;
        }
        if (in_array($tool, ['figure', 'pet'], true)) {
            if (ProductPrice::enabled()) {
                return null;
            }
            $tiers = app(StatuePrice::class)->tiers();

            return $tiers ? Money::price($tiers[0][1])->format() : null;
        }
        $prices = collect((array) config('site.example_items'))->where('tool', $tool)->map(fn ($i) => $i['price'][Money::CZK] ?? null);

        return $prices->isEmpty() || $prices->contains(null) ? null : Money::of((float) $prices->min(), Money::CZK)->format();
    }

    /**
     * "A print by us from …": the lowest price of an order as the calculator charges it, from the farm's settings
     * (/admin/farm/settings: the minimum with VAT, rounded up to the farm's step, as FarmPricingProfile does). No
     * number is typed into a text. In crowns only; null elsewhere or with no minimum set.
     */
    public static function minOrderPrice(): ?string
    {
        if (Currency::current() !== Money::CZK) {
            return null;
        }
        $settings = app(FarmSettings::class);
        // no order is cheaper than the fixed fee of an order, whatever the minimum says (PriceCalculator: net = max(time + material + fixed_fee, min_price))
        $net = max((float) $settings->get('min_price'), (float) $settings->get('fixed_fee'));
        $min = PriceCalculator::roundUp($net * (1 + (float) $settings->get('vat_percent') / 100), (float) $settings->get('rounding'));

        return $min > 0 ? Money::of($min, Money::CZK)->format() : null;
    }

    /** The last day an order still arrives before Christmas, as the page says it (the farm's setting; null when none or gone by). */
    public static function christmas(): ?string
    {
        $raw = (string) app(FarmSettings::class)->get('christmas_deadline');
        if ($raw === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return null;
        }
        $date = Carbon::createFromFormat('Y-m-d', $raw)->startOfDay();
        if ($date->isPast() && ! $date->isToday()) {
            return null;
        }
        // a paused farm promises Christmas only when its pause ends by that day, a closed one never (docs/AL.md §23.5)
        if (! FarmState::allowsPromiseBy($date)) {
            return null;
        }
        $locale = app()->getLocale();

        return $date->locale($locale)->isoFormat(match ($locale) {
            'cs' => 'D. M.',
            'es' => 'D [de] MMMM',
            default => 'D MMMM',
        });
    }

    /**
     * Photographed prints of the gift tools, newest first (App\Domain\Tools\ToolPhotos: paid, finished, with the customer's
     * consent). Empty until the farm has such photos; the page then leaves the section out.
     *
     * @return list<array{url: string, webp: ?string, material: ?string, at: ?string, tool: string}>
     */
    public static function prints(int $limit = 3): array
    {
        $out = [];
        foreach (self::giftKeys() as $key) {
            if (! config('tools.'.$key)) {
                continue;
            }
            foreach (ToolPhotos::for($key) as $photo) {
                $out[] = $photo + ['tool' => $key];
            }
        }
        usort($out, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

        return array_slice($out, 0, max(1, $limit));
    }
}
