<?php

namespace App\Domain\Maty;

use App\Domain\Generation\PedestalChanger;
use App\Domain\Generation\Refusals;
use App\Models\MatyTalk;

/**
 * The state of the page a message comes with, as the page's script reports it (resources/js/site/maty.ts): which page, whether
 * a photo is chosen, the last refusal, the chosen values, the price the page shows; on the order's page the state of the
 * order, the colours, the delivery, the total, the consents. It goes to the model beside the visitor's words, so only known
 * keys in known shapes pass: a truth value, a whole number, a short code, a short text of the page. Anything else is dropped.
 */
final class MatyState
{
    /** The guide's steps (maty.ts): the fixed bubble the visitor saw last. */
    public const GUIDE = ['photo', 'create', 'consent', 'wait', 'ready', 'price', 'failed', 'refused', 'limit',
        'o_wait', 'o_color', 'o_delivery', 'o_point', 'o_address', 'o_email', 'o_terms', 'o_video', 'o_pay', 'o_failed', 'o_stall', 'o_recalc',
        'closed', 'o_closed', 'o_nocolor'];

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public static function clean(array $in, string $page): array
    {
        $bool = fn (string $k): bool => filter_var($in[$k] ?? false, FILTER_VALIDATE_BOOL);
        $out = ['page' => $page, 'guide' => in_array($in['guide'] ?? null, self::GUIDE, true) ? $in['guide'] : null];
        if ($page === MatyTalk::PAGE_PET) {
            $values = is_array($in['values'] ?? null) ? $in['values'] : [];
            $out += [
                'has_photo' => $bool('has_photo'),
                'last_refusal' => in_array($in['last_refusal'] ?? null, Refusals::codes(), true) ? $in['last_refusal'] : null,
                'recheck' => $bool('recheck'),
                'making' => $bool('making'),
                'statue_ready' => $bool('statue_ready'),
                'failed' => $bool('failed'),
                'limit_reached' => $bool('limit_reached'),
                'consent_photo' => $bool('consent_photo'),
                'values' => array_filter([
                    'size_mm' => is_numeric($values['size_mm'] ?? null) ? max(1, min(1000, (int) $values['size_mm'])) : null,
                    'style' => in_array($values['style'] ?? null, Maty::petStyles(), true) ? $values['style'] : null,
                    'base' => in_array($values['base'] ?? null, Maty::BASES, true) ? $values['base'] : null,
                    'name' => self::text($values['name'] ?? null, Maty::NAME_MAX),
                    'name_side' => in_array($values['name_side'] ?? null, PedestalChanger::PET_NAME_SIDES, true) ? $values['name_side'] : null,
                ], fn ($v) => $v !== null && $v !== ''),
                'price' => self::text($in['price'] ?? null, 60),
                'delivery_from' => self::text($in['delivery_from'] ?? null, 60),
                'controls' => self::controls($in['controls'] ?? null, $page),
            ];
        } else {
            $out += [
                'order_state' => self::code($in['order_state'] ?? null),
                'calculating' => $bool('calculating'),
                'failed' => $bool('failed'),
                'can_pay' => $bool('can_pay'),
                'statue_page' => $bool('statue_page'),
                'price' => self::text($in['price'] ?? null, 60),
                'delivery_price' => self::text($in['delivery_price'] ?? null, 60),
                'total' => self::text($in['total'] ?? null, 60),
                'print_time' => self::text($in['print_time'] ?? null, 60),
                'arrival' => self::text($in['arrival'] ?? null, 160),
                'colors' => self::colors($in['colors'] ?? null),
                // the page offers no colour at all right now (no printer ready): nothing to choose, nothing to pay
                'colour_unavailable' => $bool('colour_unavailable') ?: null,
                'delivery' => self::delivery($in['delivery'] ?? null),
                'email_filled' => $bool('email_filled'),
                'consent_terms' => $bool('consent_terms'),
                'consent_video' => $bool('consent_video'),
                'coat' => self::code($in['coat'] ?? null),
                'controls' => self::controls($in['controls'] ?? null, $page),
            ];
        }

        return array_filter($out, fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * The colours of the order by their role: what is chosen and what the page offers for it (code and name).
     *
     * @return array<string, array{chosen?: string, offered: list<array{code: string, name: string}>}>
     */
    private static function colors(mixed $in): array
    {
        $out = [];
        foreach (MatyActions::COLOR_ROLES as $role => $param) {
            $row = is_array($in) && is_array($in[$role] ?? null) ? $in[$role] : null;
            if ($row === null) {
                continue;
            }
            $offered = [];
            foreach (array_slice(is_array($row['offered'] ?? null) ? $row['offered'] : [], 0, 60) as $c) {
                $code = self::colorCode(is_array($c) ? ($c['code'] ?? null) : null);
                if ($code !== null) {
                    $offered[] = ['code' => $code, 'name' => self::text($c['name'] ?? null, 40) ?? $code];
                }
            }
            $out[$role] = array_filter(['chosen' => self::colorCode($row['chosen'] ?? null), 'offered' => $offered], fn ($v) => $v !== null);
        }

        return $out;
    }

    /** @return array{chosen?: string, offered?: list<string>, country?: string} */
    private static function delivery(mixed $in): array
    {
        if (! is_array($in)) {
            return [];
        }
        $offered = array_values(array_filter(array_map(self::code(...), array_slice(is_array($in['offered'] ?? null) ? $in['offered'] : [], 0, 8))));

        return array_filter(['chosen' => self::code($in['chosen'] ?? null), 'offered' => $offered,
            'country' => is_string($in['country'] ?? null) && preg_match('/^[A-Z]{2}$/', $in['country']) ? $in['country'] : null,
            // what the delivery still waits for (maty_order.ts): the way, the pickup point, a line of the address
            'needs' => in_array($in['needs'] ?? null, ['way', 'point', 'address'], true) ? $in['needs'] : null], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * The controls the page has on it right now, of those a "show" button may bring into view (MatyActions::SHOW).
     *
     * @return list<string>
     */
    private static function controls(mixed $in, string $page): array
    {
        return array_values(array_intersect(MatyActions::SHOW[$page] ?? [], is_array($in) ? array_filter($in, 'is_string') : []));
    }

    /** A code of the page: letters, digits, an underscore, a dash. */
    public static function code(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9_\-]{1,40}$/', $v) ? $v : null;
    }

    /** A colour's code as the farm writes it (a spool's code or a built-in name; may hold a dot, a hash, a colon). */
    public static function colorCode(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9_.:#\-]{1,60}$/', $v) ? $v : null;
    }

    /** A short text of the page (a price as it is shown, a name): one line, no control characters, cut to its length. */
    public static function text(mixed $v, int $max): ?string
    {
        if (! is_string($v) && ! is_numeric($v)) {
            return null;
        }
        $v = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', mb_scrub((string) $v, 'UTF-8')));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
