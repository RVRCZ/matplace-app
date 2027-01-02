<?php

namespace App\Domain\Generation;

use App\Http\Controllers\Api\GenerationController;
use App\Models\GenerationRequest;
use App\Models\Intake;
use Illuminate\Support\Facades\Lang;

/**
 * What a customer is told when a model is not started or does not come out (the owner, 5 Dec 2026: a face photo on the
 * trophy page was refused three times and to him the page "crashed"): one title and one sentence saying WHY and WHAT TO DO
 * NEXT, in the words of the page he is on. "Choose Bust" is advice of the figure page only; the trophy page offers a
 * ready-made figure or a description instead.
 *
 * Texts: `refusal.<page>.<code>`, else `refusal.any.<code>` (lang/src/pass_log.json). Every reason the photo check can
 * answer on a page (self::ON_PAGE) has that page's own sentence; tests/Feature/RefusalMessagesTest.php fails when a page or a
 * reason is added without one. The same texts go to the page's script for what only the browser sees (no connection, a
 * broken answer): self::forPage(). docs/X.md §11.
 */
final class Refusals
{
    /** Who asks: the two kinds of the figure page, the pet alone and with its owner, the trophy page by its subject, the giant statue, the part designer, the home page. */
    public const PAGES = ['bust', 'figure', 'pet', 'pet_owner', 'trophy', 'trophy_pet', 'giant', 'part', 'home'];

    /** The photo check's own words (VisionDescriber::moderate). */
    public const CHECK_WORDS = ['cropped', 'no_animal', 'no_person', 'several', 'several_people', 'face_hidden', 'pose'];

    /** …and what a free sentence of the check is sorted into (self::photoCode). */
    public const PHOTO = [...self::CHECK_WORDS, 'unclear', 'content', 'unknown'];

    /** What the check can answer where: each of these has the page's own sentence. */
    public const ON_PAGE = [
        'bust' => ['no_person', 'cropped', 'face_hidden', 'unclear', 'content', 'unknown'],
        'figure' => ['cropped', 'unclear', 'content', 'unknown'],
        'pet' => ['no_animal', 'several', 'cropped', 'pose', 'unclear', 'content', 'unknown'],
        'pet_owner' => ['no_animal', 'no_person', 'several', 'several_people', 'cropped', 'pose', 'unclear', 'content', 'unknown'],
        'trophy' => ['cropped', 'unclear', 'content', 'unknown'],
        'trophy_pet' => ['no_animal', 'several', 'cropped', 'pose', 'unclear', 'content', 'unknown'],
        'giant' => ['cropped', 'unclear', 'content', 'unknown'],
        'part' => ['unclear', 'content', 'unknown'],
        'home' => [],
    ];

    /** Every other reason a model is not started or not made; a page may have its own sentence, `refusal.any.*` has them all. */
    public const OTHER = ['wish', 'unfit', 'not_prepared', 'refused', 'failed', 'limit', 'global_limit', 'credit', 'throttled', 'consent', 'too_big', 'not_image', 'prompt', 'wish_long', 'name_long', 'validation', 'unavailable', 'network'];

    /** The title over the sentence, by what kind of trouble it is. */
    public const TITLES = [
        'photo' => self::PHOTO,
        'wish' => ['wish', 'wish_long'],
        'unfit' => ['unfit'],
        // the photo could not be cleaned before the model (PhotoPrep::NOT_PREPARED): nothing was made, try again in a few minutes
        'prepare' => ['not_prepared'],
        // the service that makes the model did not take the picture (self::GENERATOR_REFUSED): another photo, not another try
        'refused' => ['refused'],
        'limit' => ['limit', 'global_limit', 'credit', 'throttled'],
        'input' => ['consent', 'too_big', 'not_image', 'prompt', 'name_long', 'validation'],
        'failed' => ['failed', 'unavailable', 'network'],
    ];

    /**
     * What a page is told (`generation.error`) when the generator's own content filter refused the picture or the words. The
     * request keeps the generator's sentence in `error` for the admin; the visitor was told to try the same again (31 Dec 2026).
     */
    public const GENERATOR_REFUSED = 'photo_refused';

    /** What stays in the sentences for the page's script to fill in. */
    private const KEEP = ['n' => ':n', 'm' => ':m', 'price' => ':price', 'missing' => ':missing'];

    /** @return string[] */
    public static function codes(): array
    {
        return [...self::PHOTO, ...self::OTHER];
    }

    /**
     * The page of a request by what it sent: `page` when the page names itself (the giant statue), the trophy page by its
     * `tool`, else the kind; nothing of those is the home page (a description or words only).
     *
     * @param  array<string, mixed>  $in
     */
    public static function page(array $in): string
    {
        $kind = (string) ($in['kind'] ?? '');
        $pet = $kind === 'pet';
        $page = (string) ($in['page'] ?? '');
        if ($page === 'giant' || $page === 'part') {
            return $page;
        }
        if (($in['tool'] ?? null) === 'trophy' || $page === 'trophy') {
            return $pet ? 'trophy_pet' : 'trophy';
        }
        if ($pet) {
            return (string) ($in['with_person'] ?? '0') === '1' || ($in['with_person'] ?? null) === true ? 'pet_owner' : 'pet';
        }

        return in_array($kind, ['bust', 'figure'], true) ? $kind : 'home';
    }

    /** The generator refused the content: in words when the task is sent, or as the state `banned` of a task (TripoGenerator::poll). */
    public static function generatorRefused(?string $error): bool
    {
        return preg_match('/content policy|^tripo_banned$/i', (string) $error) === 1;
    }

    /** The code (self::OTHER) of the sentence for a failed generation, by the error it keeps. */
    public static function failureCode(?string $error): string
    {
        return match (true) {
            $error === PhotoPrep::UNFIT => 'unfit',
            $error === PhotoPrep::NOT_PREPARED => 'not_prepared',
            self::generatorRefused($error) => 'refused',
            default => 'failed',
        };
    }

    /** The page a generation was asked from, by what it keeps of the request. */
    public static function pageOf(GenerationRequest $g): string
    {
        $d = (array) $g->description;
        if ($g->type === 'scad') {
            // a technical part: designed on its own page or by the home page (the intake keeps who asked, IntakeDesign::startParam)
            $by = is_string($d['intake'] ?? null) ? (Intake::where('token', $d['intake'])->first()?->answer['design']['by'] ?? null) : null;

            return $by === 'part' ? 'part' : 'home';
        }

        return self::page(['kind' => $d['kind'] ?? null, 'with_person' => ! empty($d['with_person']), 'page' => $d['page'] ?? null,
            'tool' => ! empty($d['trophy']) || ! empty($d['trophy_words']) ? 'trophy' : null]);
    }

    /**
     * The check's reason as one of self::PHOTO: its own word as it is, a free sentence of the content rules sorted into
     * "not allowed" (content), "nothing clear to make a model of" (unclear) or "we do not know" (unknown). The raw words are
     * kept in the pass log, so a sentence sorted wrongly can be found.
     */
    public static function photoCode(string $raw): string
    {
        $code = GenerationController::reasonCode($raw);
        if (in_array($code, self::CHECK_WORDS, true)) {
            return $code;
        }
        if (preg_match('/nud|naked|sexual|porn|explicit|erotic|violen|gore|blood|hate|nazi|swastika|weapon|gun|knife|rifle|minor|underage/', $code)) {
            return 'content';
        }
        // the check's own word with something added ("several animals", "cropped at the waist")
        foreach (['several_people', 'no_animal', 'no_person', 'face_hidden', 'several', 'cropped', 'pose'] as $word) {
            if (str_starts_with($code, $word.'_')) {
                return $word;
            }
        }
        if (preg_match('/cropped|cut_off|cuts_off/', $code)) {
            return 'cropped';
        }
        if (preg_match('/clear|single|subject|multiple|several|more_than|many|blur|dark|visible|empty|nothing|partial|unrecogni/', $code)) {
            return 'unclear';
        }

        return 'unknown';
    }

    /** The translation key the sentence of a page and a code comes from: the page's own, else the common one, else "we do not know". */
    public static function key(string $page, string $code): string
    {
        foreach (["refusal.{$page}.{$code}", "refusal.any.{$code}", "refusal.{$page}.unknown", 'refusal.any.unknown'] as $key) {
            if (Lang::has($key, 'cs', false)) {
                return $key;
            }
        }

        return 'refusal.any.unknown';
    }

    /** @param  array<string, string|int|float>  $replace */
    public static function message(string $page, string $code, array $replace = []): string
    {
        return (string) __(self::key($page, $code), $replace + ['max' => WishReader::MAX, 'mb' => GenerationController::PHOTO_MB]);
    }

    public static function title(string $code): string
    {
        foreach (self::TITLES as $group => $codes) {
            if (in_array($code, $codes, true)) {
                return (string) __("refusal.title.{$group}");
            }
        }

        return (string) __('refusal.title.failed');
    }

    /**
     * What goes into a refusing answer beside its `error`: the code, the title and the sentence.
     *
     * @param  array<string, string|int|float>  $replace
     * @return array{code: string, title: string, message: string}
     */
    public static function answer(string $page, string $code, array $replace = []): array
    {
        return ['code' => $code, 'title' => self::title($code), 'message' => self::message($page, $code, $replace)];
    }

    /**
     * The sentence of a reached limit: how many free models there are a day and what is next (an account gives more, or
     * tomorrow), with what the page still offers today (a ready-made figure, an own model).
     */
    public static function limit(string $page, string $reason, int $limit, int $loginLimit, bool $guest, string $price = '', string $missing = ''): array
    {
        $code = match ($reason) {
            'global_limit' => 'global_limit', 'credit' => 'credit', default => 'limit',
        };
        $text = self::message($page, $code, ['n' => $limit, 'm' => $loginLimit, 'price' => $price, 'missing' => $missing]);
        if ($code === 'limit') {
            $text .= ' '.__($guest && $loginLimit > $limit ? 'refusal.any.limit.account' : 'refusal.any.limit.tomorrow', ['m' => $loginLimit]);
        }
        if (Lang::has("refusal.{$page}.limit.else", 'cs', false)) {
            $text .= ' '.__("refusal.{$page}.limit.else");
        }

        return ['code' => $code, 'title' => self::title($code), 'message' => $text];
    }

    /**
     * The texts of a page for its script (window.MP_REFUSALS): the sentences of every code and the titles, for what the server
     * cannot say itself (no connection, an answer that is no JSON) and as the fallback of an answer without a sentence.
     *
     * @return array{page: string, titles: array<string, string>, groups: array<string, string>, messages: array<string, string>, wish_keep: string}
     */
    public static function forPage(string $page): array
    {
        $groups = [];
        foreach (self::TITLES as $group => $codes) {
            foreach ($codes as $code) {
                $groups[$code] = $group;
            }
        }

        return [
            'page' => $page,
            'titles' => collect(array_keys(self::TITLES))->mapWithKeys(fn (string $g) => [$g => (string) __("refusal.title.{$g}")])->all(),
            'groups' => $groups,
            'messages' => collect(self::codes())->mapWithKeys(fn (string $c) => [$c => self::message($page, $c, self::KEEP)])->all(),
            'wish_keep' => (string) __('refusal.any.wish_keep'),
        ];
    }
}
