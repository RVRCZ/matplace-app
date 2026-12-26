<?php

namespace App\Http\Controllers;

use App\Domain\Farm\OrderService;
use App\Support\ClosedText;
use App\Support\LandingPage;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Lang;

/**
 * Static pages: about us, contact, questions and answers, complaints, terms of use, business terms, cookies.
 * The texts are lang/<locale>/pages.php (the admin does not edit them); the address says which page.
 */
class PageController extends Controller
{
    /** page key → the last part of its address */
    public const PAGES = [
        'about' => 'about', 'contact' => 'contact', 'faq' => 'faq', 'complaints' => 'complaints',
        'terms' => 'terms', 'business_terms' => 'business-terms', 'cookies' => 'cookies',
        'business' => 'business',   // 3D printing for businesses: the business intent of the tools as a page (docs/AN.md §8)
        'praha' => '3d-tisk-praha',   // the local entry page for the search "3D tisk Praha": we deliver there, the page names no place of the farm (docs/AP.md §8)
        'ai_model' => 'print-ai-model',   // a model made in an AI chat: how to get its file and have it printed (plan of 23 Dec 2026, stage 4)
    ];

    /** The name of a page's route: `pages.<page>`, except the page for businesses, which the home page and the tools know as `tools.business`. */
    public static function routeName(string $page): string
    {
        return $page === 'business' ? 'tools.business' : 'pages.'.$page;
    }

    /** What we print from: the materials of the price calculator with what each stands up to, and what is loaded right now. */
    public function materials(OrderService $orders): View
    {
        $materials = array_filter((array) config('materials.items'), fn (array $m) => isset($m['props']) && ($m['slice'] ?? true) !== false);
        uasort($materials, fn (array $a, array $b) => $a['sort'] <=> $b['sort']);

        return view('pages.materials', [
            'materials' => $materials,
            'loaded' => config('farm.enabled') ? $orders->loadedMaterials()->map(fn ($m) => $m->label())->unique()->values() : collect(),
        ]);
    }

    /**
     * A closed farm (PricesShown, docs/AL.md §23.9) on the pages that sell the print: /3d-tisk-praha, /business and /print-ai-model name
     * no price and promise no print with us (ClosedText; their table of real prices goes too), /faq keeps its answers for
     * the customers whose orders wait but names no price and asks nothing about one. The titles, the description and the
     * H1 stay; the other pages (about, terms, complaints, cookies, contact) are the company's and the law's, left as they are.
     *
     * @param  array<string, mixed>  $texts
     * @return array<string, mixed>
     */
    private static function closed(string $page, array $texts): array
    {
        if (! ClosedText::hidden() || ! in_array($page, ['praha', 'business', 'faq', 'ai_model'], true)) {
            return $texts;
        }
        $sell = $page !== 'faq';
        $text = fn (string $t): string => $sell ? ClosedText::text($t) : ClosedText::prices($t);
        if (isset($texts['lead']) && is_string($texts['lead'])) {
            $texts['lead'] = $text($texts['lead']);
        }
        $texts['description'] = isset($texts['description']) && is_string($texts['description']) ? ClosedText::prices($texts['description']) : ($texts['description'] ?? null);
        $sections = [];
        foreach ((array) ($texts['sections'] ?? []) as $section) {
            unset($section['prices']);
            $section['p'] = array_values(array_filter(array_map($text, (array) ($section['p'] ?? [])), fn ($p) => $p !== ''));
            $section['li'] = array_values(array_filter(array_map($text, (array) ($section['li'] ?? [])), fn ($p) => $p !== ''));
            if (isset($section['steps'])) {
                $section['steps'] = ClosedText::steps((array) $section['steps']);
            }
            // a heading that promises the print ("Jak objednat"): its section goes, or says what the tools make
            if ($sell && ClosedText::promises((string) ($section['h'] ?? ''))) {
                if (empty($section['tools'])) {
                    continue;
                }
                $section['h'] = __('closed.tools.heading');
            }
            if ($section['p'] || $section['li'] || ! empty($section['tools']) || ! empty($section['steps']) || ! empty($section['prompt'])) {
                $sections[] = $section;
            }
        }
        $texts['sections'] = $sections;
        if (isset($texts['items'])) {
            $texts['items'] = ClosedText::faq((array) $texts['items'], null, $sell);
        }

        return $texts;
    }

    public function __invoke(string $page): View
    {
        abort_unless(isset(self::PAGES[$page]) && Lang::has('pages.'.$page.'.title'), 404);

        // today's delivery prices in the visitor's currency where a text names them (:cz_point …, App\Support\LandingPage)
        $numbers = LandingPage::numbers();
        $fill = function ($value) use (&$fill, $numbers) {
            return is_array($value) ? array_map($fill, $value) : (is_string($value) ? strtr($value, $numbers) : $value);
        };

        return view('pages.static', ['key' => $page, 'page' => self::closed($page, $fill((array) __('pages.'.$page))), 'updated' => Lang::has('pages.updated') ? __('pages.updated') : null]);
    }
}
