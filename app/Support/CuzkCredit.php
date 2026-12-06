<?php

namespace App\Support;

/**
 * The source line the ČÚZK licence asks for (CC BY 4.0: "ČÚZK, [year]", a link to the terms, the change described), one wording for the
 * map tool's page, the salespeople's offers, their e-mail and public page (docs/W.md sections 16–17).
 */
final class CuzkCredit
{
    public const TERMS = 'https://cuzk.gov.cz/Predpisy/Podminky-poskytovani-prostor-dat-a-sitovych-sluzeb/Podminky-poskytovani-prostorovych-dat-CUZK.aspx';

    /** "Zdroj dat: ČÚZK, 2026 (ZABAGED®, DMR 5G, DMP, Ortofoto ČR, RÚIAN), licence CC BY 4.0, data upravena (3D model)" in the current language */
    public static function line(): string
    {
        return __('map.attribution.cuzk', ['year' => now()->year]);
    }
}
