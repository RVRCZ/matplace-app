<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** The page "Tisk modelu z AI" (plan of 23 Dec 2026, stage 4): how a model gets from a chat to the print, in three languages. */
class AiModelPageTest extends TestCase
{
    use RefreshDatabase;

    private const LOCALES = ['' => 'cs', '/en' => 'en', '/es' => 'es'];

    public function test_the_page_has_its_steps_prompt_upload_and_questions_in_three_languages(): void
    {
        config(['farm.enabled' => true, 'farm.public' => true]);
        foreach (self::LOCALES as $prefix => $locale) {
            $html = (string) $this->get($prefix.'/print-ai-model')->assertOk()->getContent();
            preg_match('/<title>(.*?)<\/title>/s', $html, $title);
            preg_match('/<meta name="description" content="([^"]*)">/', $html, $description);
            $this->assertLessThanOrEqual(60, mb_strlen(html_entity_decode($title[1])), "$locale title: $title[1]");
            $this->assertLessThanOrEqual(155, mb_strlen(html_entity_decode($description[1])), "$locale description: $description[1]");
            $this->assertStringContainsString(e(__('pages.ai_model.h1', [], $locale)), $html);
            $this->assertSame(4, preg_match_all('/<li id="step-\d"/', $html), $locale);
            $this->assertStringContainsString(e(__('pages.ai_model.sections.1.prompt', [], $locale)), $html);
            $this->assertStringContainsString('250 × 250 × 250 mm', __('pages.ai_model.sections.1.prompt', [], $locale));
            $this->assertSame(2, substr_count($html, 'data-page-upload'), $locale);
            $this->assertStringContainsString('href="'.localized_route('home', [], $locale).'#router-file"', $html);
            foreach (['ChatGPT', 'Claude', '3D Builds', '"@type":"FAQPage"', '"@type":"HowTo"', '"@type":"Service"', 'hreflang="en"', 'rel="canonical"', 'data-key="figure"'] as $needle) {
                $this->assertStringContainsString($needle, $html, $locale);
            }
            $this->assertStringNotContainsString('noindex', $html);
            $this->assertStringNotContainsString('pages.ai_model', $html, 'no missing text');
        }
    }

    public function test_the_home_page_the_footer_and_the_sitemap_lead_to_it(): void
    {
        foreach (self::LOCALES as $prefix => $locale) {
            $link = 'href="'.localized_route('pages.ai_model', [], $locale).'"';
            $html = (string) $this->get($prefix ?: '/')->assertOk()->getContent();
            $this->assertSame(3, substr_count($html, $link), "$locale: under the two ways in, among the cards, and in the footer");
            $this->assertStringContainsString($link.' data-gift="ai_model"', $html, $locale);
            $this->assertStringContainsString('img/home/tools/ai_model-800.jpg', $html, $locale);
            $this->assertStringNotContainsString('data-gift="topper"', $html, "$locale: the card stands in the place of the cake topper");
        }
        $dir = sys_get_temp_dir().'/mp_ai_'.uniqid();
        config(['seo.sitemap_dir' => $dir]);
        $this->artisan('matplace:sitemap')->assertSuccessful();
        foreach (self::LOCALES as $locale) {
            $this->assertStringContainsString('<loc>'.localized_route('pages.ai_model', [], $locale).'</loc>', (string) file_get_contents("{$dir}/sitemap-tools-{$locale}.xml"));
        }
        File::deleteDirectory($dir);
    }

    /** A closed farm: the way from the chat to a checked file stays, the order and the price go. */
    public function test_a_closed_farm_keeps_the_how_to_and_promises_no_print(): void
    {
        config(['farm.enabled' => true, 'farm.public' => true]);
        config(['farm.open' => false, 'farm.state' => 'closed']);
        foreach (self::LOCALES as $prefix => $locale) {
            $html = (string) $this->get($prefix.'/print-ai-model')->assertOk()->getContent();
            $article = substr($html, (int) strpos($html, '<article'), strpos($html, '</article>') - strpos($html, '<article'));
            $this->assertStringContainsString('data-farm-closed', $article, $locale);
            $this->assertSame(3, preg_match_all('/<li id="step-\d"/', $article), "$locale: the step of the order is gone");
            foreach ([0, 1, 2] as $step) {
                $this->assertStringContainsString(e(__("pages.ai_model.sections.0.steps.{$step}.name", [], $locale)), $article, "$locale: step $step");
                $this->assertStringContainsString(e(__("pages.ai_model.sections.0.steps.{$step}.text", [], $locale)), $article, "$locale: step $step");
            }
            $this->assertStringNotContainsString(e(__('pages.ai_model.items.1.q', [], $locale)), $article, "$locale: the question about the price");
            foreach (__('pages.ai_model.sections', [], $locale) as $section) {
                $this->assertStringContainsString(e($section['h']), $article, $locale);
                foreach ($section['li'] ?? [] as $li) {
                    $this->assertStringContainsString(e($li), $article, $locale);
                }
            }
            $this->assertStringContainsString('data-page-prompt', $article, $locale);
        }
    }
}
