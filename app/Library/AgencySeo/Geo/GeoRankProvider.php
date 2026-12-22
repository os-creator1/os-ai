<?php

namespace App\Library\AgencySeo\Geo;

/** Google Maps results as seen from specific coordinates. */
interface GeoRankProvider
{
    public function key(): string;

    public function configured(): bool;

    /**
     * @param  list<array{lat: float, lng: float}>  $points
     * @return list<?list<array{name: string, domain: ?string, position: int}>> one entry per point, in order; null = that point failed
     */
    public function search(string $keyword, array $points): array;
}
