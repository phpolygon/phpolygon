<?php

declare(strict_types=1);

namespace PHPolygon\Geo;

/**
 * One feature of a GeoJSON document. Positions are [longitude, latitude] in degrees; rings carry no repeated
 * closing point, the first ring of a polygon is its outline, the rest are holes.
 */
final readonly class GeoFeature
{
    /**
     * @param array<string, mixed> $properties
     * @param list<list<list<array{0: float, 1: float}>>> $polygons rings per polygon
     * @param list<list<array{0: float, 1: float}>> $lines
     * @param list<array{0: float, 1: float}> $points
     */
    public function __construct(
        public array $properties = [],
        public array $polygons = [],
        public array $lines = [],
        public array $points = [],
    ) {
    }
}
