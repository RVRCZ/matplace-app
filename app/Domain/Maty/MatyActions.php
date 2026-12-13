<?php

namespace App\Domain\Maty;

use App\Domain\Farm\FarmState;
use App\Domain\Generation\PedestalChanger;
use App\Models\MatyTalk;
use App\Support\SiteNumbers;
use Illuminate\Support\Facades\Lang;

/**
 * The buttons under an answer of Maty. The model only proposes them: here each one is held against what the page really has
 * (the type for this page, the keys, the ranges, the lists the page state offers) and anything else is dropped before the
 * answer leaves the server. At most two stay. The words on a button are the site's own, never the model's: a button cannot
 * promise a discount. Nothing is carried out here or by the model; the page does a step when the visitor presses its button.
 *
 * A consent is never among the things a button "does" for the visitor: `consent` only shows the button that carries the exact
 * wording of the box, and `create` without the consent to the photo becomes that button.
 */
final class MatyActions
{
    public const TYPES = ['pick_photo', 'set', 'create', 'order', 'recheck_photo', 'consent', 'pay', 'to_statue', 'show', 'tool', 'leave_question'];

    public const ON_PAGE = [
        MatyTalk::PAGE_PET => ['pick_photo', 'set', 'create', 'order', 'recheck_photo', 'consent', 'show', 'tool', 'leave_question'],
        MatyTalk::PAGE_ORDER => ['set', 'consent', 'pay', 'to_statue', 'show', 'tool', 'leave_question'],
    ];

    /**
     * The controls of a page a "show" button may bring into view (it only scrolls to the control and frames it; the visitor
     * fills or ticks it himself). A walk as a customer on 12 Dec 2026: asked how to take back the consent to the video she said
     * "the button will take you there" and had no such button; asked for the second line under the name she offered a report of
     * an error of the page. A control is offered only while the page's script says it is on the page (`controls` of the state).
     */
    public const SHOW = [
        MatyTalk::PAGE_PET => ['name', 'second_line', 'size', 'wish', 'look'],
        MatyTalk::PAGE_ORDER => ['colors', 'delivery', 'email', 'code', 'terms', 'video'],
    ];

    public const MAX = 2;

    /** The longest wish a "create" button may carry into the page's field (the field itself takes WishReader::MAX). */
    public const WISH_MAX = 120;

    /** The colours of an order by their role in the page state → the key of `set` that changes them. */
    public const COLOR_ROLES = ['statue' => 'color', 'base' => 'base_color', 'name' => 'name_color'];

    /** The consents a button may show, per page. */
    public const CONSENTS = [MatyTalk::PAGE_PET => ['photo'], MatyTalk::PAGE_ORDER => ['terms', 'video']];

    /**
     * @param  mixed  $raw  the model's `actions`
     * @param  array<string, mixed>  $state  the cleaned state of the page (MatyState::clean)
     * @return list<array{type: string, label: string, params: array<string, mixed>}>
     */
    public static function clean(mixed $raw, array $state, string $locale): array
    {
        $page = (string) ($state['page'] ?? MatyTalk::PAGE_PET);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $action) {
            $type = is_array($action) ? ($action['type'] ?? null) : null;
            if (! is_string($type) || ! in_array($type, self::ON_PAGE[$page] ?? [], true)) {
                continue;
            }
            $params = self::params($type, is_array($action['params'] ?? null) ? $action['params'] : [], $state);
            if ($params === null) {
                continue;
            }
            // the consent is the visitor's own tap: "create" before it is the button with the wording of the box
            // (what the tap was for goes with it: once the consent is given the page makes the statue, with the wish if there
            // was one. 12 Dec 2026: after the consent nothing was made and the talk had no button left)
            if ($type === 'create' && empty($state['consent_photo'])) {
                [$type, $params] = ['consent', ['which' => 'photo', 'then' => 'create'] + $params];
            }
            $key = $type.'|'.json_encode($params);
            $out[$key] ??= ['type' => $type, 'label' => self::label($type, $params, $state, $locale), 'params' => $params];
            if (count($out) === self::MAX) {
                break;
            }
        }

        return array_values($out);
    }

    /** One fixed button of the site (the guide, a failure, a limit): the same shape as the model's, with the site's words. */
    public static function fixed(string $type, array $params, array $state, string $locale): array
    {
        return ['type' => $type, 'label' => self::label($type, $params, $state, $locale), 'params' => $params];
    }

    /**
     * The parameters of a button as the page can take them, or null when the button makes no sense in this state.
     *
     * @return array<string, mixed>|null
     */
    private static function params(string $type, array $in, array $state): ?array
    {
        $page = (string) ($state['page'] ?? MatyTalk::PAGE_PET);
        switch ($type) {
            case 'pick_photo':
            case 'leave_question':
                return [];
            case 'to_statue':
                // back to the statue's own page: only when the order's page knows the way (MatyOrder::statueUrl)
                return ! empty($state['statue_page']) ? [] : null;
            case 'create':
                // a photo is chosen and nothing is being made right now; with a statue already there it is made again, and a
                // wish (what should differ from the photo, the page's own field) goes with it in the visitor's words
                if (empty($state['has_photo']) || ! empty($state['making'])) {
                    return null;
                }
                $wish = MatyState::text($in['wish'] ?? null, self::WISH_MAX);

                return $wish !== null && $wish !== '' ? ['wish' => $wish] : [];
            case 'order':
                // a closed farm takes no order (Maty::farm): the button would lead nowhere
                return ! empty($state['statue_ready']) && empty($state['making']) && ($state['farm'] ?? null) !== FarmState::CLOSED ? [] : null;
            case 'recheck_photo':
                return ! empty($state['recheck']) && PhotoRecheck::on() ? [] : null;
            case 'pay':
                // never towards the payment while the farm is closed for this order or no colour can be chosen
                return ! empty($state['can_pay']) && ($state['farm'] ?? null) !== FarmState::CLOSED && empty($state['colour_unavailable']) ? [] : null;
            case 'consent':
                $which = $in['which'] ?? null;

                // a consent already given is not asked for again
                return in_array($which, self::CONSENTS[$page] ?? [], true) && empty($state['consent_'.$which]) ? ['which' => $which] : null;
            case 'show':
                $what = $in['what'] ?? null;

                return in_array($what, self::SHOW[$page] ?? [], true) && in_array($what, (array) ($state['controls'] ?? []), true) ? ['what' => $what] : null;
            case 'tool':
                // another page of the site that makes what the visitor asks for (Maty::tools): the button opens it, the
                // address is the site's own, never the model's
                $tool = is_string($in['tool'] ?? null) ? $in['tool'] : '';
                $url = Maty::toolUrl($tool);

                return $url !== null ? ['tool' => $tool, 'url' => $url] : null;
            case 'set':
                $out = $page === MatyTalk::PAGE_PET ? self::petValues($in) : self::orderValues($in, $state);

                return $out ?: null;
        }

        return null;
    }

    /** The controls of the pet page: the size of the table, a look and a base the page offers, the name as it may be written. */
    private static function petValues(array $in): array
    {
        $out = [];
        if (is_numeric($in['size_mm'] ?? null)) {
            $mm = (int) (round((float) $in['size_mm'] / Maty::SIZE_STEP) * Maty::SIZE_STEP);
            // a size outside the slider is not bent to its end: the visitor asked for something the page does not make
            if ($mm >= Maty::SIZE_MIN && $mm <= Maty::SIZE_MAX) {
                $out['size_mm'] = $mm;
            }
        }
        if (in_array($in['style'] ?? null, Maty::petStyles(), true)) {
            $out['style'] = $in['style'];
        }
        if (in_array($in['base'] ?? null, Maty::BASES, true)) {
            $out['base'] = $in['base'];
        }
        $name = MatyState::text($in['name'] ?? null, Maty::NAME_MAX);
        if ($name !== null && isset($in['name']) && mb_strlen(trim((string) $in['name'])) <= Maty::NAME_MAX) {
            $out['name'] = $name;
        }
        if (in_array($in['name_side'] ?? null, PedestalChanger::PET_NAME_SIDES, true)) {
            $out['name_side'] = $in['name_side'];
        }

        return $out;
    }

    /** The controls of the order's page: a colour only from the list the page offers for that role, a delivery the page offers. */
    private static function orderValues(array $in, array $state): array
    {
        $out = [];
        foreach (self::COLOR_ROLES as $role => $param) {
            $offered = array_column((array) ($state['colors'][$role]['offered'] ?? []), 'code');
            if (is_string($in[$param] ?? null) && in_array($in[$param], $offered, true)) {
                $out[$param] = $in[$param];
            }
        }
        if (is_string($in['delivery'] ?? null) && in_array($in['delivery'], (array) ($state['delivery']['offered'] ?? []), true)) {
            $out['delivery'] = $in['delivery'];
        }

        return $out;
    }

    /** The words on a button, in the page's language: the name of the page's own control, or what the button sets. */
    public static function label(string $type, array $params, array $state, string $locale): string
    {
        $say = fn (string $key, array $replace = []): string => trim(strip_tags((string) Lang::get($key, $replace, $locale)));
        switch ($type) {
            case 'pick_photo':
                return $say(! empty($state['has_photo']) || ! empty($state['last_refusal']) ? 'maty.act.pick_other' : 'maty.act.pick_photo');
            case 'create':
                if (($params['wish'] ?? '') !== '') {
                    // the wish stands on the button, so the visitor sees what the tap writes into the page's field
                    $label = $say('maty.act.again.wish', ['wish' => (string) $params['wish']]);

                    return mb_strlen($label) > 70 ? $say('maty.act.again.wished') : $label;
                }

                return $say(! empty($state['statue_ready']) ? 'maty.act.again' : 'pet.submit');
            case 'order':
                return $say('maty.act.order');
            case 'recheck_photo':
                return $say('maty.act.recheck');
            case 'pay':
                return $say('maty.act.pay');
            case 'leave_question':
                return $say('maty.act.question');
            case 'to_statue':
                return $say('maty.act.to_statue');
            case 'show':
                return $say('maty.show.'.$params['what']);
            case 'tool':
                return $say('maty.act.tool', ['name' => $say('tools.'.$params['tool'].'.title')]);
            case 'consent':
                // the wording of the box itself, never shortened (maty.ts reads the real box's text when it is on the page)
                return $say(['photo' => 'pet.consent', 'terms' => 'farm.order.terms', 'video' => 'youtube.consent.label'][$params['which']] ?? 'pet.consent');
        }
        $parts = [];
        foreach ($params as $key => $value) {
            $parts[] = match ($key) {
                'size_mm' => $say('maty.set.size', ['size' => str_replace("\u{00A0}", ' ', SiteNumbers::cm((float) $value, $locale))]),
                'style' => $say('maty.set.style', ['style' => $say('pet.style.'.$value)]),
                'base' => $say('maty.set.base', ['base' => $say('pet.base.'.$value)]),
                'name' => $say('maty.set.name', ['name' => (string) $value]),
                'name_side' => $say('maty.set.name_side', ['side' => $say('pet.name_side.'.$value)]),
                'color', 'base_color', 'name_color' => $say('maty.set.'.$key, ['color' => self::colorName((string) $value, array_search($key, self::COLOR_ROLES, true), $state)]),
                'delivery' => $say('maty.set.delivery', ['delivery' => $say('farm.delivery.'.$value)]),
                default => '',
            };
        }
        $label = implode(', ', array_filter($parts));

        return $label === '' || mb_strlen($label) > 60 ? $say('maty.set.all') : $label;
    }

    private static function colorName(string $code, string|false $role, array $state): string
    {
        foreach ((array) ($state['colors'][$role]['offered'] ?? []) as $c) {
            if (($c['code'] ?? null) === $code) {
                return (string) ($c['name'] ?? $code);
            }
        }

        return $code;
    }
}
