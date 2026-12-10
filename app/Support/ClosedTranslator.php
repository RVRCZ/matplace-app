<?php

namespace App\Support;

use Illuminate\Translation\Translator;

/**
 * The translator of the site with one addition: while a closed farm hides prices and the print from this visitor
 * (PricesShown::hidden), a text that has a "<key>.closed" variant in lang/<locale>.json is said in that variant –
 * everywhere the key is used (views, the texts handed to the scripts, NextStep::text). The variant is a string written
 * for the closed farm: no price, no calculation, the download instead of the print (docs/AL.md §23.9).
 */
class ClosedTranslator extends Translator
{
    public function get($key, array $replace = [], $locale = null, $fallback = true)
    {
        if (is_string($key) && $key !== '' && ! str_ends_with($key, '.closed')) {
            $at = $locale ?: $this->locale;
            $this->load('*', '*', $at);
            $closed = $this->loaded['*']['*'][$at][$key.'.closed'] ?? null;
            if (is_string($closed) && $closed !== '' && PricesShown::hidden()) {
                return $this->makeReplacements($closed, $replace);
            }
        }

        return parent::get($key, $replace, $locale, $fallback);
    }

    /** The text as written, never its closed variant: a title or a meta description, which stay the same in every state (SEO). */
    public function original(string $key, array $replace = [], ?string $locale = null): string
    {
        return (string) parent::get($key, $replace, $locale);
    }

    /** __() without the closed variant (the translator of the site is this one; anything else has no variants at all). */
    public static function seo(string $key, array $replace = [], ?string $locale = null): string
    {
        $t = app('translator');

        return $t instanceof self ? $t->original($key, $replace, $locale) : (string) __($key, $replace, $locale);
    }
}
