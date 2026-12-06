<?php

namespace App\Domain\Tools;

use App\Domain\Intake\IntakePlace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Finding the place of a map from measurements (/tools/map, type "place") in the Czech register of territorial
 * identification, addresses and real estate (RÚIAN) by the survey's own search service, nothing else:
 *
 *   suggest   …/RUIAN/MapServer/exts/GeocodeSOE/suggest?text=…        → [{text, magicKey, type}] what the typed letters may mean
 *   find      …/RUIAN/MapServer/exts/GeocodeSOE/find?text=…&magicKey=… → the point of the one picked (outSR 4326)
 *   query     …/RUIAN/MapServer/12/query (a point, no geometry back)   → the municipality a point lies in, or none: abroad
 *
 * (the interface: geoportal.cuzk.gov.cz/Dokumenty/Rozhrani_GeocodeSOE.pdf and Vyuziti_extenze_GeococeSOE_a_funkce_QUERY.pdf;
 * free, no key, © ČÚZK; a user who overloads the services may be cut off, so every answer is kept and the questions
 * share the survey's rate limit with the measurements of MapCuzk.)
 *
 * The browser never asks the survey: the page asks MapApiController, which asks here. What comes out is a place of
 * the map's search as the page already takes it: {name, kind, country, display, lat, lon}.
 */
class MapPlaceSearch
{
    public const GEOCODER = 'https://ags.cuzk.cz/arcgis/rest/services/RUIAN/MapServer/exts/GeocodeSOE/';

    /** the register's layers offered (the service's own names of them) → the kind the page names the place by */
    public const KINDS = ['Obec' => 'municipality', 'CastObce' => 'part', 'Ulice' => 'road', 'AdresniMisto' => 'address'];

    /** suggestions shown at most; the service is asked for more, since it also answers with layers the page leaves out */
    public const SHOWN = 8;

    private const ASKED = 24;

    /** days a suggestion list / a picked place is kept (streets and addresses change slowly) */
    private const KEEP_SUGGESTIONS = 1;

    private const KEEP_PLACES = 30;

    private const COUNTRY = 'Česko';

    /**
     * What the typed letters may mean: municipalities, their parts, streets and addresses, in the service's order
     * (municipalities first), at most SHOWN. `$whole`: the words are a whole name, maybe in the case a sentence put it
     * in ("mapa Štěnovic"): the forms IntakePlace knows are tried until one finds something.
     *
     * @return list<array{text: string, key: string, kind: string}>
     *
     * @throws MapDataUnavailable `cuzk_search_down`, `busy`
     */
    public function suggest(string $q, bool $whole = false, string $lang = 'cs'): array
    {
        $q = trim((string) preg_replace('/\s+/u', ' ', $q));
        if (mb_strlen($q) < 2) {
            return [];
        }
        $tries = $whole ? array_slice(array_values(array_unique([...IntakePlace::tries($q, $lang), $q])), 0, 3) : [$q];
        foreach ($tries as $name) {
            $found = Cache::remember('map:cuzk:suggest:'.md5(mb_strtolower($name)), now()->addDays(self::KEEP_SUGGESTIONS), fn () => $this->ask($name));
            if ($found) {
                return $found;
            }
        }

        return [];
    }

    /**
     * The place of a suggestion picked (its key as `suggest` gave it; the text is what the visitor saw), or null when the
     * register no longer has it.
     *
     * @return array{name: string, kind: string, country: string, display: string, lat: float, lon: float}|null
     *
     * @throws MapDataUnavailable
     */
    public function pick(string $key, string $text): ?array
    {
        if (! preg_match('/^\d{1,2}_\d{1,10}$/', $key)) {
            return null;
        }
        $text = trim(mb_substr($text, 0, 160));

        // (a place that is not found is not kept: null is not remembered by the cache)
        return Cache::remember('map:cuzk:place:'.$key, now()->addDays(self::KEEP_PLACES), function () use ($key, $text) {
            $found = $this->get('find', ['text' => $text !== '' ? $text : $key, 'magicKey' => $key, 'outSR' => 4326, 'maxLocations' => 1, 'f' => 'json'])['locations'][0] ?? null;
            $at = $found['feature']['geometry'] ?? null;
            if (! is_array($found) || ! isset($at['x'], $at['y']) || ! is_numeric($at['x']) || ! is_numeric($at['y'])) {
                return null;
            }
            $type = (string) ($found['feature']['attributes']['Type'] ?? '');
            $display = trim((string) ($found['name'] ?? '')) ?: $text;
            // the suggestion says more than the register's own name of a municipality ("Lhota (Kladno)"): the district tells
            // one Lhota from another; the name on the map is the name alone
            $shown = $text !== '' ? $text : $display;

            return ['name' => self::nameOf($shown, self::KINDS[$type] ?? 'place'), 'kind' => self::KINDS[$type] ?? 'place', 'country' => self::COUNTRY, 'display' => mb_substr($shown, 0, 160),
                'lat' => round((float) $at['y'], 6), 'lon' => round((float) $at['x'], 6)];
        });
    }

    /**
     * Is a point one the measurements exist for? ['inside' => true, 'name' => the municipality] · ['inside' => false]
     * (abroad: outside the country's box, or in no Czech municipality) · ['inside' => null] when the register does not
     * answer (the point is then let through: the heights themselves say the rest, as everywhere in MapCuzk).
     *
     * @return array{inside: bool|null, name?: string}
     */
    public function country(float $lat, float $lon): array
    {
        if (! MapCuzk::covers($lat, $lon)) {
            return ['inside' => false];
        }
        $key = 'map:cuzk:obec-at:'.sprintf('%.4f|%.4f', $lat, $lon);
        $known = Cache::get($key);
        if (is_array($known)) {
            return $known;
        }
        try {
            $this->slot();
            $res = Http::timeout(8)->withHeaders(['User-Agent' => MapData::USER_AGENT])->get(sprintf(MapCuzk::VECTOR, 'RUIAN', 12), [
                'geometry' => sprintf('%.6f,%.6f', $lon, $lat), 'geometryType' => 'esriGeometryPoint', 'inSR' => 4326, 'spatialRel' => 'esriSpatialRelIntersects',
                'outFields' => 'kod,nazev', 'returnGeometry' => 'false', 'f' => 'json',
            ]);
        } catch (\Throwable) {
            return ['inside' => null];
        }
        $features = $res->ok() ? $res->json('features') : null;
        if (! is_array($features)) {
            return ['inside' => null];
        }
        $name = trim((string) ($features[0]['attributes']['nazev'] ?? ''));
        $out = $features ? ['inside' => true, 'name' => $name] : ['inside' => false];
        Cache::put($key, $out, now()->addDays(self::KEEP_PLACES));

        return $out;
    }

    /**
     * One question to `suggest`: the layers the page offers, a municipality's part of the same name left out (it is the
     * same dot on the map), in the service's order.
     *
     * @return list<array{text: string, key: string, kind: string}>
     */
    private function ask(string $q): array
    {
        $out = [];
        $seen = [];
        foreach ((array) ($this->get('suggest', ['text' => $q, 'maxSuggestions' => self::ASKED, 'f' => 'json'])['suggestions'] ?? []) as $s) {
            $kind = self::KINDS[(string) ($s['type'] ?? '')] ?? null;
            $text = trim((string) ($s['text'] ?? ''));
            $key = (string) ($s['magicKey'] ?? '');
            if ($kind === null || $text === '' || ! preg_match('/^\d{1,2}_\d{1,10}$/', $key)) {
                continue;
            }
            if ($kind === 'part' && isset($seen['municipality|'.$text])) {
                continue;
            }
            $seen[$kind.'|'.$text] = true;
            $out[] = ['text' => mb_substr($text, 0, 160), 'key' => $key, 'kind' => $kind];
            if (count($out) >= self::SHOWN) {
                break;
            }
        }

        return $out;
    }

    /**
     * The name a map carries (the page writes it on the strip in front of the map, 40 letters at most): "Štěnovice
     * (Plzeň-jih)" → "Štěnovice", "Luční, Štěnovice" → "Luční", "Klatovská třída 455/12, Jižní Předměstí, 30100 Plzeň" →
     * "Klatovská třída 455/12"; a house of a village without streets ("č.p. 4, 33209 Útušice") keeps its village.
     */
    private static function nameOf(string $text, string $kind): string
    {
        $name = match ($kind) {
            'municipality', 'part' => trim((string) preg_replace('/\s*\([^)]*\)\s*$/u', '', $text)),
            'road' => trim(explode(',', $text)[0]),
            'address' => preg_match('/^č\./u', $text) ? trim((string) preg_replace('/,\s*\d{5}\s+/u', ', ', $text)) : trim(explode(',', $text)[0]),
            default => $text,
        };

        return mb_substr($name !== '' ? $name : $text, 0, MapBuilder::TEXTS['name']);
    }

    /**
     * One GET of the search service, its JSON. The service says its errors in the body of a 200, too.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     *
     * @throws MapDataUnavailable
     */
    private function get(string $operation, array $query): array
    {
        $this->slot();
        try {
            $res = Http::timeout(8)->connectTimeout(4)->withHeaders(['User-Agent' => MapData::USER_AGENT])->get(self::GEOCODER.$operation, $query);
        } catch (\Throwable $e) {
            throw new MapDataUnavailable('cuzk_search_down', $operation.' '.class_basename($e));
        }
        $json = $res->json();
        if (! $res->ok() || ! is_array($json) || isset($json['error'])) {
            throw new MapDataUnavailable('cuzk_search_down', $operation.' '.$res->status());
        }

        return $json;
    }

    /** The survey's servers get at most four questions a second from us, measurements and searches together (MapCuzk). */
    private function slot(): void
    {
        for ($i = 0; $i < 8; $i++) {
            if (RateLimiter::attempt('map:cuzk', 4, fn () => true, 1)) {
                return;
            }
            usleep(250_000);
        }
        throw new MapDataUnavailable('busy', 'map:cuzk');
    }
}
