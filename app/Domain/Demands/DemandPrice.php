<?php

namespace App\Domain\Demands;

use App\Domain\Farm\CharmPrice;
use App\Domain\Farm\FarmGate;
use App\Domain\Farm\FarmSettings;
use App\Domain\Farm\FarmState;
use App\Domain\Farm\PriceCalculator;
use App\Domain\Farm\Shipping;
use App\Domain\Farm\StatuePrice;
use App\Support\Money;

/**
 * The price an offer may name before any model exists (docs/AY.md §3). Only numbers the farm really charges: the fixed
 * tiers of a statue from a photo (`statue_prices`) and of a key ring (`charm_prices`) by the size the wish names, a
 * tool's example price where a real calculation gave one (config/site.php), else the lowest price of an order. A size
 * nobody named gives "from" the smallest tier, never a guess. In crowns, with VAT.
 */
final class DemandPrice
{
    /** The price is the tier of the named size: the order will charge exactly this. */
    public const FIXED = 'fixed';

    /** The lowest the thing costs; the tool's page says the real price once the design is made. */
    public const FROM = 'from';

    public const NONE = 'none';

    /** The tools whose price is a tier of `statue_prices`. */
    private const STATUES = ['figure', 'pet'];

    public function __construct(private readonly FarmSettings $settings, private readonly StatuePrice $statues, private readonly CharmPrice $charms, private readonly Shipping $shipping) {}

    /**
     * @param  array<string, mixed>  $params  the router's parameters (size_mm, copies)
     * @return array{kind: string, unit: ?float, copies: int, total: ?float, size_mm: ?int, basis: string, line: string, tiers: list<array{0: float, 1: float}>, shipping: ?string}
     */
    public function for(?string $tool, array $params): array
    {
        $copies = max(1, (int) ($params['copies'] ?? 1));
        $size = is_numeric($params['size_mm'] ?? null) ? (int) $params['size_mm'] : null;
        $ship = $this->shipping->cheapestHome(Money::CZK)?->format('cs');
        $out = fn (string $kind, ?float $unit, string $basis, array $tiers = []) => [
            'kind' => $kind, 'unit' => $unit, 'copies' => $copies, 'total' => $unit !== null ? round($unit * $copies, 2) : null, 'size_mm' => $size,
            'basis' => $basis, 'line' => self::line($kind, $unit, $copies), 'tiers' => $tiers, 'shipping' => $ship,
        ];

        // a farm a stranger cannot order from names no price (the pages do not either): closed, or not offered to the public
        if (! FarmGate::offered(null) || FarmState::isClosed()) {
            return $out(self::NONE, null, 'Farma teď nepřijímá objednávky, cenu nenabízíme.');
        }
        if ($tool === null) {
            return $out(self::NONE, null, 'Žádný nástroj: cena až po upřesnění.');
        }

        $tiers = in_array($tool, self::STATUES, true) ? $this->statues->tiers() : ($tool === 'charm' ? $this->charms->tiers() : []);
        if ($tiers) {
            $what = $tool === 'charm' ? 'přívěsek' : 'soška';
            if ($size === null) {
                return $out(self::FROM, $tiers[0][1], sprintf('Velikost nezazněla: nejmenší pásmo (%s do %d mm).', $what, $tiers[0][0]), $tiers);
            }
            foreach ($tiers as [$upTo, $price]) {
                if ($size <= $upTo * (1 + StatuePrice::TOLERANCE) + 1e-6) {
                    return $out(self::FIXED, $price, sprintf('Pevná cena: %s %d mm spadá do pásma do %d mm.', $what, $size, $upTo), $tiers);
                }
            }

            return $out(self::FROM, end($tiers)[1], sprintf('%d mm je nad posledním pásmem (%d mm): cena se počítá, níž než poslední pásmo nejde.', $size, end($tiers)[0]), $tiers);
        }

        // a tool with a real calculation of its example (config/site.php): the cheapest of them
        $examples = collect((array) config('site.example_items'))->where('tool', $tool)->map(fn ($i) => $i['price'][Money::CZK] ?? null)->filter();
        if ($examples->isNotEmpty()) {
            return $out(self::FROM, (float) $examples->min(), 'Cena příkladu nástroje z kalkulačky; přesnou ukáže stránka nástroje.');
        }

        // anything else: no order is cheaper than this (IntakePage::minOrderPrice)
        $net = max((float) $this->settings->get('min_price'), (float) $this->settings->get('fixed_fee'));
        $min = PriceCalculator::roundUp($net * (1 + (float) $this->settings->get('vat_percent') / 100), (float) $this->settings->get('rounding'));

        return $min > 0
            ? $out(self::FROM, (float) $min, 'Nástroj nemá pevnou cenu: nejnižší cena objednávky; přesnou ukáže stránka nástroje do minuty.')
            : $out(self::NONE, null, 'Nástroj nemá pevnou cenu; ukáže ji stránka nástroje do minuty.');
    }

    private static function line(string $kind, ?float $unit, int $copies): string
    {
        if ($unit === null || $kind === self::NONE) {
            return '';
        }
        $one = Money::czk($unit)->format('cs');
        if ($kind === self::FROM) {
            return 'od '.$one.($copies > 1 ? ' za kus' : '');
        }

        return $copies > 1 ? $copies.' × '.$one.' = '.Money::czk(round($unit * $copies, 2))->format('cs') : $one;
    }
}
