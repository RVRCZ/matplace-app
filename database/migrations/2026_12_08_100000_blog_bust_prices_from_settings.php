<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The article "Jak vzniká busta z fotky" lives only in the database (cs, en, es; resources/blog/cs/_import is its old export,
 * blog:sync does not write it). It still said a bust prints for 99 / 130 / 200 Kč and "one model a day without an account,
 * three with one" (Roman, 8 Dec 2026). The stale passages become the price table and the numbers that are written in when
 * the page is shown (App\Support\BlogEmbeds: [prices: statue], {guest}, {account}, {cz_point}), so they follow the settings.
 *
 * Only a passage still worded as in the export is changed; an article edited since keeps its words (nothing fails).
 * down() leaves the text as it is: the old numbers were wrong.
 */
return new class extends Migration
{
    private const SLUG = 'jak-vznika-busta-z-fotky';

    public function up(): void
    {
        $row = DB::table('posts')->where('slug', self::SLUG)->first();
        if (! $row) {
            return;
        }
        $body = (array) json_decode((string) $row->body, true);
        $changed = false;
        foreach (self::rules() as $locale => $rules) {
            if (! isset($body[$locale]) || ! is_string($body[$locale])) {
                continue;
            }
            $text = str_replace("\r\n", "\n", $body[$locale]);
            foreach ($rules as $rule) {
                $text = isset($rule['from']) ? self::between($text, $rule['from'], $rule['to'], $rule['with']) : str_replace($rule['find'], $rule['with'], $text);
            }
            if ($text !== str_replace("\r\n", "\n", $body[$locale])) {
                $body[$locale] = $text;
                $changed = true;
            }
        }
        if ($changed) {
            DB::table('posts')->where('id', $row->id)->update(['body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => now()]);
        }
    }

    public function down(): void {}

    /** The text from `$from` to the end of `$to` (both included) replaced by `$with`; the text as it was when either is missing. */
    private static function between(string $text, string $from, string $to, string $with): string
    {
        $start = strpos($text, $from);
        $end = $start === false ? false : strpos($text, $to, $start);

        return $start === false || $end === false ? $text : substr($text, 0, $start).$with.substr($text, $end + strlen($to));
    }

    /** @return array<string, list<array<string, string>>> */
    private static function rules(): array
    {
        return [
            'cs' => [
                ['find' => '**Kolik modelů zdarma.** Jeden model denně bez účtu, tři s účtem.', 'with' => '**Kolik modelů zdarma.** Denně {guest} bez účtu, {account} s účtem.'],
                ['from' => 'Pro představu jedna skutečná moderní busta z kalkulace, z PLA+:', 'to' => 'Přesné číslo pro tu svou uvidíte hned po vytvoření modelu.',
                    'with' => "Busta má pevnou cenu podle velikosti (nejdelší strany), včetně modelu na míru:\n\n[prices: statue]\n\nK ceně se připočte doprava, Zásilkovnou na výdejní místo v Česku {cz_point}. Velikost změníte před objednáním a cena se podle ní upraví."],
                ['find' => 'Busty v tabulce je nepotřebovaly;', 'with' => 'Busty, které jsme tiskli, je nepotřebovaly;'],
                ['find' => 'Tisk trvá asi 2 h 40 min místo hodiny a stojí 200 Kč místo 99 Kč.', 'with' => 'Tisk trvá asi 2 h 40 min místo hodiny.'],
            ],
            'en' => [
                ['find' => '**How many for free.** One model a day without an account, three with one.', 'with' => '**How many for free.** {guest} a day without an account, {account} with one.'],
                ['from' => 'For an idea, one real modern bust from the calculator, in PLA+:', 'to' => 'and your own figure right after the model is made.',
                    'with' => "A bust has a fixed price by size (its longest side), the custom model included:\n\n[prices: statue]\n\nDelivery is extra, by Packeta to a pick-up point in Czechia {cz_point}. Change the size before ordering and the price follows."],
                ['find' => 'The busts in the table needed none;', 'with' => 'The busts we printed needed none;'],
                ['find' => 'Printing takes about 2 h 40 min instead of an hour and costs 200 CZK instead of 99.', 'with' => 'Printing takes about 2 h 40 min instead of an hour.'],
            ],
            'es' => [
                ['find' => '**Cuántos gratis.** Un modelo al día sin cuenta, tres con cuenta.', 'with' => '**Cuántos gratis.** {guest} al día sin cuenta, {account} con cuenta.'],
                ['from' => 'Para hacerse una idea, un busto moderno real en la calculadora, en PLA+:', 'to' => 'y el de su busto justo después de crear el modelo.',
                    'with' => "Un busto tiene un precio fijo según el tamaño (su lado más largo), con el modelo a medida incluido:\n\n[prices: statue]\n\nEl envío va aparte: con Packeta a un punto de recogida en Chequia {cz_point}. Cambie el tamaño antes de pedir y el precio se ajusta."],
                ['find' => 'Los bustos de la tabla no los necesitaron;', 'with' => 'Los bustos que imprimimos no los necesitaron;'],
                ['find' => 'La impresión tarda unas 2 h 40 min en vez de una hora y cuesta 200 CZK en vez de 99.', 'with' => 'La impresión tarda unas 2 h 40 min en vez de una hora.'],
            ],
        ];
    }
};
