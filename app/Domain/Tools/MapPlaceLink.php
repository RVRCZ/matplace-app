<?php

namespace App\Domain\Tools;

/**
 * A point read from what a visitor pasted into the map tool (/tools/map): plain coordinates, or the coordinates a link
 * of a map site carries in its own text. Nothing is ever fetched: a link is only a string here, so a short link (which
 * says where it leads only when opened) is refused with a request for the whole link or the coordinates.
 *
 * Read:
 *   coordinates   "49.6712, 13.3987" · "49,6712 13,3987" · "49.6712N 13.3987E" · "N 49°40.272' E 13°23.922'" ·
 *                 "49°40'16.3"N 13°23'55.3"E" (also the Czech S/J/V/Z when V or Z is there) · "geo:49.6712,13.3987"
 *   Google Maps   …/@49.6712,13.3987,17z · …!3d49.6712!4d13.3987 (the pin, taken before the view's centre) ·
 *                 ?q=49.6712,13.3987 · ?ll= · ?query= · ?destination= · /place/49.6712,13.3987
 *   mapy.cz/.com  ?x=13.3987&y=49.6712 (x is the longitude) · ?q=49.6712N,13.3987E · ?id=13.3987,49.6712&source=coor
 *   OpenStreetMap #map=17/49.6712/13.3987 · ?mlat=49.6712&mlon=13.3987
 *   any site      ?lat=…&lon=… (lng, long) · ?ll=lat,lon · ?center=lat,lon · ?cp=lat~lon
 */
final class MapPlaceLink
{
    /** the reasons a text is refused for (texts `map.link.<reason>`) */
    public const SHORT = 'short_link';

    public const NO_COORDINATES = 'no_coordinates';

    public const LINK_WITHOUT = 'link_without';

    /** hosts (and their paths) whose links only redirect: the place is not in their text */
    private const SHORT_LINKS = '~^(?:maps\.app\.goo\.gl|goo\.gl|g\.co|g\.page|bit\.ly|t\.co|tinyurl\.com|osm\.org/go|(?:www\.)?openstreetmap\.org/go|(?:[a-z]{2}\.)?mapy\.(?:cz|com)/s)(?:/|$)~i';

    private const NUMBER = '-?\d{1,3}(?:\.\d+)?';

    /**
     * The point a text names: ['lat' => …, 'lon' => …] (six decimals), or ['error' => one of the reasons above].
     *
     * @return array{lat: float, lon: float}|array{error: string}
     */
    public static function read(string $text): array
    {
        $text = trim(mb_substr($text, 0, 2000));
        if ($text === '') {
            return ['error' => self::NO_COORDINATES];
        }
        if (preg_match('~^geo:\s*('.self::NUMBER.')\s*,\s*('.self::NUMBER.')~i', $text, $m)) {
            return self::point((float) $m[1], (float) $m[2]) ?? ['error' => self::NO_COORDINATES];
        }
        $link = self::linkIn($text);
        if ($link === null) {
            return self::coordinates($text) ?? ['error' => self::NO_COORDINATES];
        }
        $bare = (string) preg_replace('~^[a-z][a-z0-9+.-]*://~i', '', $link);
        if (preg_match(self::SHORT_LINKS, (string) preg_replace('~^www\.~i', '', $bare))) {
            return ['error' => self::SHORT];
        }

        return self::fromLink($bare) ?? ['error' => self::LINK_WITHOUT];
    }

    /** The link a text holds (the text may be a sentence with a link in it), or null when it holds none. */
    private static function linkIn(string $text): ?string
    {
        if (preg_match('~https?://\S+~i', $text, $m)) {
            return $m[0];
        }
        // a link copied without its scheme: "mapy.cz/zakladni?x=…", "www.google.com/maps/@…"
        if (preg_match('~^(?:[a-z0-9-]+\.)+[a-z]{2,}(?:/\S*)?$~i', $text) && preg_match('~[a-z]~i', $text)) {
            return $text;
        }

        return null;
    }

    /**
     * The coordinates in a link's own text (scheme already cut off).
     *
     * @return array{lat: float, lon: float}|null
     */
    private static function fromLink(string $link): ?array
    {
        $n = self::NUMBER;
        $host = strtolower((string) preg_replace('~[/?#].*$~', '', $link));
        $whole = rawurldecode($link);
        // the question and the fragment, read as pairs (a + is a space there; an old mapy.cz fragment starts with "!")
        $query = [];
        foreach (preg_split('~[?#&]~', (string) preg_replace('~^[^?#]*~', '', $link)) ?: [] as $pair) {
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $k = strtolower(ltrim($k, '!'));
            if ($k !== '' && ! isset($query[$k])) {
                $query[$k] = trim(rawurldecode(str_replace('+', ' ', $v)));
            }
        }
        $num = fn (string $k): ?float => isset($query[$k]) && preg_match('~^'.$n.'$~', $query[$k]) ? (float) $query[$k] : null;
        // OpenStreetMap: the marker (mlat, mlon) says more than the view (#map=zoom/lat/lon)
        if ($num('mlat') !== null && $num('mlon') !== null) {
            return self::point($num('mlat'), $num('mlon'));
        }
        // Google Maps: the pin of the place shown (!3d lat !4d lon) says more than the centre of the view (@lat,lon)
        if (preg_match('~!3d('.$n.')!4d('.$n.')~', $whole, $m) || preg_match('~@('.$n.'),('.$n.')(?:,|/|\?|$)~', $whole, $m)) {
            return self::point((float) $m[1], (float) $m[2]);
        }
        if (preg_match('~[#&?]map=\d+(?:\.\d+)?/('.$n.')/('.$n.')~', $whole, $m)) {
            return self::point((float) $m[1], (float) $m[2]);
        }
        foreach (['lon', 'lng', 'long', 'longitude'] as $k) {
            $lat = $num('lat') ?? $num('latitude');
            if ($lat !== null && $num($k) !== null) {
                return self::point($lat, $num($k));
            }
        }
        if (preg_match('~(?:^|\.)mapy\.(?:cz|com)$~', $host)) {
            // mapy.cz: x is the longitude, y the latitude; a point picked on the map is id=lon,lat with source=coor
            if (($query['source'] ?? '') === 'coor' && preg_match('~^('.$n.'),('.$n.')$~', $query['id'] ?? '', $m)) {
                return self::point((float) $m[2], (float) $m[1]);
            }
            if (isset($query['q']) && ($p = self::coordinates($query['q']))) {
                return $p;
            }
            if ($num('x') !== null && $num('y') !== null) {
                return self::point($num('y'), $num('x'));
            }
        }
        foreach (['q', 'query', 'll', 'center', 'destination', 'daddr', 'sll', 'cp', 'loc'] as $k) {
            if (isset($query[$k]) && ($p = self::coordinates(str_replace(['~', 'loc:'], [', ', ''], $query[$k])))) {
                return $p;
            }
        }
        // a pair with decimals in the path: /place/49.6712,13.3987 · /search/49.6712,+13.3987 · /dir//49.6712,13.3987
        if (preg_match('~/('.'-?\d{1,2}\.\d{3,}'.'),[\s+]*('.'-?\d{1,3}\.\d{3,}'.')(?:[/?#,]|$)~', (string) preg_replace('~[?#].*$~', '', $whole), $m)) {
            return self::point((float) $m[1], (float) $m[2]);
        }

        return null;
    }

    /**
     * Plain coordinates: two numbers (degrees), four (degrees and minutes) or six (degrees, minutes, seconds), with or
     * without the letters of the sides of the world. Any other word in the text and it is not coordinates.
     *
     * @return array{lat: float, lon: float}|null
     */
    public static function coordinates(string $text): ?array
    {
        $text = trim((string) preg_replace('~^\s*(?:gps|loc|souřadnice|coordinates|coordenadas)\s*:?\s*~iu', '', $text));
        // decimal commas ("49,6712, 13,3987", "49°40'16,3"N"): taken as such when no number is written with a point and
        // exactly two numbers have one (a single "49,13" is a latitude and a longitude)
        if (! str_contains($text, '.') && preg_match_all('~\d+,\d+~', $text) === 2) {
            $text = (string) preg_replace('~(\d+),(\d+)~', '$1.$2', $text);
        }
        if (! preg_match('~^[-\d.,;\s°º˚\'’′´`"”″NSEWJVZ]+$~iu', $text)) {
            return null;
        }
        preg_match_all('~(?<![\d.])-?\d+(?:\.\d+)?|[NSEWJVZ]~iu', $text, $m);
        $numbers = $letters = [];
        foreach ($m[0] as $token) {
            is_numeric($token) ? $numbers[] = $token : $letters[] = strtoupper($token);
        }
        $per = count($numbers) / 2;
        if (! in_array($per, [1, 2, 3], true) || ! in_array(count($letters), [0, 2], true)) {
            return null;
        }
        $angles = [];
        foreach (array_chunk($numbers, (int) $per) as $parts) {
            $deg = (float) $parts[0];
            $min = (float) ($parts[1] ?? 0);
            $sec = (float) ($parts[2] ?? 0);
            // minutes and seconds are below 60 and unsigned; with them the degrees are whole
            if ($min < 0 || $min >= 60 || $sec < 0 || $sec >= 60 || ($per > 1 && str_contains($parts[0], '.')) || ($per > 2 && str_contains((string) $parts[1], '.'))) {
                return null;
            }
            $angles[] = (str_starts_with(trim($parts[0]), '-') ? -1 : 1) * (abs($deg) + $min / 60 + $sec / 3600);
        }
        [$a, $b] = $angles;
        if ($letters) {
            // Czech letters (S sever, J jih, V východ, Z západ) when one that English does not have is there
            $czech = (bool) array_intersect($letters, ['J', 'V', 'Z']);
            $side = fn (string $l): ?array => match (true) {
                $l === 'N' || ($czech && $l === 'S') => ['lat', 1],
                $l === 'J' || (! $czech && $l === 'S') => ['lat', -1],
                $l === 'E' || $l === 'V' => ['lon', 1],
                $l === 'W' || $l === 'Z' => ['lon', -1],
                default => null,
            };
            [$first, $second] = [$side($letters[0]), $side($letters[1])];
            if (! $first || ! $second || $first[0] === $second[0] || $a < 0 || $b < 0) {
                return null;
            }
            [$a, $b] = [$a * $first[1], $b * $second[1]];

            return $first[0] === 'lat' ? self::point($a, $b) : self::point($b, $a);
        }
        // no letters: the latitude first, as map sites write it; the other way round only when that alone gives a point of
        // Czechia ("13.3987, 49.6712"), the country the measured maps are made for
        if (! MapCuzk::covers($a, $b) && MapCuzk::covers($b, $a)) {
            [$a, $b] = [$b, $a];
        }

        return self::point($a, $b);
    }

    /** @return array{lat: float, lon: float}|null a point of the globe (the zero point is nobody's place: a link with empty fields) */
    private static function point(float $lat, float $lon): ?array
    {
        if (abs($lat) > 90 || abs($lon) > 180 || ($lat == 0.0 && $lon == 0.0)) {
            return null;
        }

        return ['lat' => round($lat, 6), 'lon' => round($lon, 6)];
    }
}
