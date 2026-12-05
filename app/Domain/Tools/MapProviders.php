<?php

namespace App\Domain\Tools;

/**
 * The providers of measurements the map tool may ask (config('maps.providers'), docs/W.md section 12), in their order:
 * the first one that covers a point serves it. Today the Czech survey alone.
 */
final class MapProviders
{
    /** @return list<MapProvider> */
    public function all(): array
    {
        $out = [];
        foreach ((array) config('maps.providers', [MapCuzk::class]) as $class) {
            if (is_string($class) && is_a($class, MapProvider::class, true)) {
                $out[] = app($class);
            }
        }

        return $out;
    }

    /** The provider that serves a point, or null (the place is then built from OpenStreetMap). */
    public function for(float $lat, float $lon): ?MapProvider
    {
        foreach ($this->all() as $p) {
            if ($p::covers($lat, $lon)) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Addresses of every provider a typed line may mean (each answers only its own country's lines).
     *
     * @return list<array{name: string, kind: string, country: string, display: string, lat: float, lon: float}>
     */
    public function addresses(string $q): array
    {
        $out = [];
        foreach ($this->all() as $p) {
            $out = array_merge($out, $p->addresses($q));
        }

        return $out;
    }
}
