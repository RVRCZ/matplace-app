<?php

namespace App\Support;

use App\Domain\Farm\FarmState;

/**
 * Does this visitor see prices, the calculation and promises of a print with us? (Roman, 9 Dec 2026; docs/AL.md §23.9)
 *
 * A closed farm (FarmState) shows a visitor who is not an admin no price at all, no button or link to the calculation or
 * the calculator and no sentence that promises a print with us: the tools themselves (design, 3D preview, dimensions)
 * and the download of the model stay. An admin sees every page exactly as with an open farm (FarmGate::offered lets him
 * order anyway). Open and paused stay as they were. The calculator's cached JSON names its mode in its address
 * (NextStep::force): a forced mode other than "farm" is a visitor's, so its texts are the closed ones too.
 *
 * One switch for the whole site: ClosedTranslator gives a "<key>.closed" text where one exists, ClosedText takes the
 * prices and the promises out of the long texts (tool pages, landing pages, sales pages, blog), and the views ask
 * forVisitor() before they show a price, the go button or a link to the calculator.
 */
final class PricesShown
{
    public static function forVisitor(): bool
    {
        return ! self::hidden();
    }

    /** The farm is closed and this visitor is not an admin (or the calculator's JSON is built for one who is not). */
    public static function hidden(): bool
    {
        if (! FarmState::isClosed()) {
            return false;
        }
        $forced = NextStep::forced();
        if ($forced !== null) {
            return $forced !== NextStep::FARM;
        }

        return ! (bool) auth()->user()?->isAdmin();
    }
}
