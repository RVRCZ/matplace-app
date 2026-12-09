<?php

namespace App\Domain\Farm;

use App\Engines\DTO\Dimensions;
use App\Models\FarmOrder;
use App\Models\GenerationRequest;
use App\Models\ModelFile;

/**
 * Fixed prices of statues made from a photo (bust, whole figure, pet), by the model's largest dimension (decided 29 Nov 2026:
 * the computed price of a statue was around 200 Kč). The tiers are the setting `statue_prices`, pairs [up to mm, CZK with VAT
 * per piece]; an empty list switches the feature off. Everything else keeps the computed price.
 *
 * A trophy (one piece of the trophy tool, or a person from a photo made on the trophy page) is priced by the trophy bands
 * (`trophy_series_prices`, TrophySeriesPrice) and the height of its figure, as one piece of a series is: a shop trophy costs
 * 100-350 Kč in Czechia, the statue price of the default figure was 690 Kč (Roman, 8 Dec 2026). A figure taller than the last
 * band, or no bands at all: the statue tiers, as before.
 */
final class StatuePrice
{
    public const KINDS = ['bust', 'figure', 'pet'];

    /**
     * How far over a tier's limit the measured piece may be and still get that tier. The slider offers whole sizes (120 mm) and
     * the page promises that tier's price, but the slicer measures the finished piece a little over (order 589, 30 Nov 2026:
     * 120 mm on the slider, 120.56 mm measured), which must not bump the price. The slider's step of 5 mm is wider than 2 %
     * of every tier below 250 mm, so the next slider value still lands in the next tier on both the page and the order (tiers
     * of 8 Dec 2026: 100 / 150 / 200 / 250 mm take up to 102 / 153 / 204 / 255 mm; the sliders offer 105, 155, 205 and end at 250).
     */
    public const TOLERANCE = 0.02;

    public function __construct(private readonly FarmSettings $settings) {}

    /**
     * @param  string  $key  statue_prices, or trophy_series_prices (TrophySeriesPrice::KEY) for a trophy
     * @return list<array{0: float, 1: float}> valid pairs, smallest size first
     */
    public function tiers(string $key = 'statue_prices'): array
    {
        $out = [];
        foreach ((array) $this->settings->get($key) as $pair) {
            if (is_array($pair) && count($pair) === 2 && is_numeric($pair[0] ?? null) && is_numeric($pair[1] ?? null) && $pair[0] > 0 && $pair[1] > 0) {
                $out[] = [(float) $pair[0], (float) $pair[1]];
            }
        }
        usort($out, fn ($a, $b) => $a[0] <=> $b[0]);

        return $out;
    }

    /**
     * bust | figure | pet when the model is a statue made from a photo, else null. A coloured twin (origin `paint`, origin_ref = the
     * source's uuid) is followed to its source. Every photo generation records its kind (GenerationService::fromPhoto).
     */
    public function kindOf(?ModelFile $file): ?string
    {
        for ($hops = 0; $file && $hops < 5; $hops++) {
            // a trophy of the trophy tool from a ready-made figure or the customer's own model (docs/AX.md): the price of a figure
            if ($file->origin === 'tool' && $file->origin_ref === 'trophy') {
                return 'figure';
            }
            if ($file->origin === 'generated' && $file->origin_ref) {
                $kind = GenerationRequest::where('token', $file->origin_ref)->first()?->description['kind'] ?? null;

                return in_array($kind, self::KINDS, true) ? $kind : null;
            }
            if ($file->origin !== 'paint' || ! $file->origin_ref) {
                return null;
            }
            $file = ModelFile::where('uuid', $file->origin_ref)->first();
        }

        return null;
    }

    /**
     * Whether this file belongs to a series of the trophy tool (two or more pieces, docs/AX.md): such a piece costs what it
     * computes to, never the fixed price of its size; the fixed price only measures the discount. Followed through the
     * coloured twin to its source like kindOf.
     */
    public function isSeries(?ModelFile $file): bool
    {
        for ($hops = 0; $file && $hops < 5; $hops++) {
            if (! empty($file->tool_params['trophy_series'])) {
                return true;
            }
            if ($file->origin !== 'paint' || ! $file->origin_ref) {
                return false;
            }
            $file = ModelFile::where('uuid', $file->origin_ref)->first();
        }

        return false;
    }

    /** A file of the trophy tool (or the coloured twin of one), followed like isSeries. */
    public function isTrophy(?ModelFile $file): bool
    {
        for ($hops = 0; $file && $hops < 5; $hops++) {
            if ($file->origin === 'tool' && $file->origin_ref === 'trophy') {
                return true;
            }
            if ($file->origin !== 'paint' || ! $file->origin_ref) {
                return false;
            }
            $file = ModelFile::where('uuid', $file->origin_ref)->first();
        }

        return false;
    }

    /**
     * The height in mm of the figure of a trophy without its base, as the file was made (before the order's own scale), or null when
     * the file is no trophy. A trophy of the trophy tool says it itself (`tool_params.trophy.target_mm`: the height the customer set,
     * which the engine makes the figure, docs/AX.md §9); one without that word, and a person from a photo made on the trophy page
     * (`description.trophy`), is measured: its height less the height of its base. Followed through the coloured twin like isTrophy.
     */
    public function trophyFigure(?ModelFile $file): ?float
    {
        for ($hops = 0; $file && $hops < 5; $hops++) {
            $own = (array) $file->tool_params;
            $made = $file->origin === 'tool' && $file->origin_ref === 'trophy';
            $photo = ! $made && $file->origin === 'generated' && $file->origin_ref
                ? GenerationRequest::where('token', $file->origin_ref)->first() : null;
            if ($made || ($photo && ! empty($photo->description['trophy']) && ($photo->description['kind'] ?? null) === 'figure')) {
                $said = $made ? ($own['trophy']['target_mm'] ?? null) : null;
                if (is_numeric($said) && (float) $said > 0) {
                    return (float) $said;
                }
                $z = (float) ($file->bbox['z'] ?? 0);
                $base = (float) ($own['pedestal_h_mm'] ?? $photo?->description['pedestal_h_mm'] ?? 0);

                return $z > 0 ? max(1.0, $z - max(0.0, $base)) : null;
            }
            if ($file->origin !== 'paint' || ! $file->origin_ref) {
                return null;
            }
            $file = ModelFile::where('uuid', $file->origin_ref)->first();
        }

        return null;
    }

    /**
     * @param  bool  $tierOnly  the fixed price of the size even for a piece of a series (what the discount is measured from)
     * @return array{kind: string, size_mm: float, unit: float, copies: int, total: float, within: bool}|null
     */
    public function forOrder(FarmOrder $order, bool $tierOnly = false): ?array
    {
        $tiers = $this->tiers();
        if (! ($kind = $this->kindOf($order->modelFile)) || (! $tierOnly && $this->isSeries($order->modelFile))) {
            return null;
        }
        $box = $order->check['piece_dims'] ?? $order->check['dims'] ?? null;
        $dims = is_array($box) ? Dimensions::fromArray($box)
            : (is_array($order->modelFile?->bbox) ? Dimensions::fromArray($order->modelFile->bbox)->scaled((float) ($order->unit_scale ?: 1) * (float) ($order->scale ?: 1)) : null);
        if (! $dims || $dims->max() <= 0) {
            return null;
        }
        // a trophy is sized by the height of its figure alone (the "Výška figury" the customer set, the owner 3 Dec 2026): neither the
        // plinth's width (a ball of 120 mm on a plaque of 134 mm would have jumped a tier, 2 Dec 2026) nor its height (the 30 mm the
        // trophies start with) moves it a tier up; a bust, a figure or a pet by its longest side as ever
        $figure = $this->trophyFigure($order->modelFile);
        $size = $figure !== null ? $figure * (float) ($order->unit_scale ?: 1) * (float) ($order->scale ?: 1) : $dims->max();
        // a trophy costs what one piece of a series of its size costs (the trophy bands); a figure the bands do not reach (a series
        // of it is an inquiry) or no bands at all: the statue tiers of its size, as before 8 Dec 2026
        $bands = $figure !== null ? $this->tiers(TrophySeriesPrice::KEY) : [];
        if ($bands && $size <= end($bands)[0] * (1 + self::TOLERANCE) + 1e-6) {
            $tiers = $bands;
        }
        if (! $tiers) {
            return null;
        }
        // within a tier its price is exact (OrderService::withStatuePrice); above the last tier the computed price applies, never
        // under the last tier's price (a floor)
        $unit = end($tiers)[1];
        $within = false;
        foreach ($tiers as [$upTo, $price]) {
            if ($size <= $upTo * (1 + self::TOLERANCE) + 1e-6) {
                $unit = $price;
                $within = true;
                break;
            }
        }
        $copies = max(1, (int) $order->copies);

        return ['kind' => $kind, 'size_mm' => round($size, 1), 'unit' => $unit, 'copies' => $copies, 'total' => round($unit * $copies, 2), 'within' => $within];
    }
}
