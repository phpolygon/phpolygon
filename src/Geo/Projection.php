<?php

declare(strict_types=1);

namespace PHPolygon\Geo;

/**
 * A map projection of the sphere. Plane coordinates are metres, x towards the east and y towards the north.
 */
interface Projection
{
    public const EARTH_RADIUS = 6371000.0;

    /** @return array{0: float, 1: float} (x, y) of a position given in degrees */
    public function project(float $longitude, float $latitude): array;

    /** @return array{0: float, 1: float} (longitude, latitude) in degrees of a point of the plane */
    public function unproject(float $x, float $y): array;
}
