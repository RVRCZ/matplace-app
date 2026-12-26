<?php

namespace App\Domain\Tools;

/**
 * Where the measurements of a faithful model of a place come from (/tools/map, type "place"; docs/W.md section 12).
 * One country's open survey is one provider: the Czech one is App\Domain\Tools\MapCuzk. The model builder
 * (engines/python/map_measured.py) and everything above it (MapBuilder, MapVillage, the page) know only this
 * interface and the shape of `sources()`, so another country is another class named in config('maps.providers').
 *
 * What a provider delivers, whatever its own services, grids and coordinate systems are:
 *
 *   surface model   heights of the surface with roofs and trees, metres above the sea     ┐ float32 TIFF tiles, the SAME
 *   terrain model   heights of the bare ground                                            ┘ grid: `resolution()` metres
 *                   a point (0.5 m gives the roofs their shapes; coarser than 1 m does not), north up, resampled by
 *                   the provider onto a square window given in Web Mercator (EPSG:3857); no data = NaN or below −1000
 *   aerial photo    true colours, JPEG tiles of the same window, about twice as fine as the heights (0.25 m), leaves on
 *   footprints      building outlines as GeoJSON polygons in WGS 84 (`layers.ruian`; `buildings`, `sheds` may be empty)
 *   roads, water    GeoJSON lines by class (`layers.roads` 79 main / 80 other / 84 streets / 83 tracks), streams as
 *                   lines, water as polygons, all WGS 84
 *   land use        optional GeoJSON polygons, WGS 84: `layers.land` {field, grass, paved, built}: a prior the photo corrects
 *   address search  lines a visitor types → points (may return nothing: the general search still works)
 *   municipality    optional: an outline and the points of its buildings (for "the whole village"); null = not offered
 *   attribution     the credit the licence asks for, written into the files and shown on the page
 *
 * The provider turns its own coordinate system into the two the builder reads (Web Mercator for the window and the
 * rasters, WGS 84 for the outlines); the builder never reprojects. It also keeps its own cache and its own rate limit.
 */
interface MapProvider
{
    /** A short name for caches, notes and logs: "cuzk". */
    public function key(): string;

    /** May this point be asked of the provider at all (roughly the country)? The heights themselves say the rest. */
    public static function covers(float $lat, float $lon): bool;

    /** Metres a point of the measured heights. */
    public function resolution(): float;

    /** The credit of the data as the files carry it ("© ČÚZK (…), CC BY 4.0"). */
    public function attribution(): string;

    /**
     * Everything the builder needs of a square window `sideM` true metres across, fetched or taken from the cache:
     * {center, side_m, raster_px, px_m, provider, attribution, height_range: [lowest, highest metres a point of the country
     * can lie at; anything else is no measurement], dmp: tiles, dmr: tiles, orto: {px, tiles}, layers: {…}}.
     *
     * @return array<string, mixed>
     *
     * @throws MapDataUnavailable
     */
    public function sources(float $lat, float $lon, int $sideM, ?callable $stage = null): array;

    /**
     * The same for a window given by its corners in Web Mercator, `$n` measured points a side (a tile with its rim).
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @return array<string, mixed>
     *
     * @throws MapDataUnavailable
     */
    public function sourcesOfBox(array $box, int $n, ?callable $stage = null): array;

    /**
     * The bare ground alone of a square of the ground (Web Mercator), `$n` points a side: what the common zero of a
     * composition is read from.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @return list<array{path: string, x: int, y: int, w: int, h: int}>
     *
     * @throws MapDataUnavailable
     */
    public function groundOfBox(array $box, int $n): array;

    /**
     * The aerial photograph of a window as one small JPEG; its path.
     *
     * @throws MapDataUnavailable
     */
    public function aerial(float $lat, float $lon, int $sideM, int $px = 600): string;

    /**
     * The aerial photograph of any rectangle in Web Mercator as one JPEG; its path.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     *
     * @throws MapDataUnavailable
     */
    public function aerialOfBox(array $box, int $w, int $h): string;

    /**
     * Addresses a typed line may mean, as places of the map's search; [] when the line is none of this country's.
     *
     * @return list<array{name: string, kind: string, country: string, display: string, lat: float, lon: float}>
     */
    public function addresses(string $q): array;

    /**
     * The municipality a point lies in: its code, name and outline in Web Mercator; null when unknown or not offered.
     *
     * @return array{code: int, name: string, rings: list<list<array{0: float, 1: float}>>}|null
     */
    public function municipality(float $lat, float $lon): ?array;

    /**
     * Where the buildings of a municipality stand, Web Mercator.
     *
     * @param  array{code: int, name: string, rings: array}  $obec
     * @return list<array{0: float, 1: float}>
     *
     * @throws MapDataUnavailable
     */
    public function buildingPoints(array $obec): array;
}
