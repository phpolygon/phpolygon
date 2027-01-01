<?php

declare(strict_types=1);

namespace PHPolygon\Geo;

use InvalidArgumentException;

/**
 * A longitude/latitude rectangle in degrees (it does not cross the antimeridian). Cutting rings to it before they
 * are projected keeps the far side of the globe, where a conic projection runs off, out of the picture.
 */
final readonly class GeoBounds
{
    public function __construct(
        public float $west,
        public float $south,
        public float $east,
        public float $north,
    ) {
        if ($east <= $west || $north <= $south) {
            throw new InvalidArgumentException('Empty geographic bounds.');
        }
    }

    public function contains(float $longitude, float $latitude): bool
    {
        return $longitude >= $this->west && $longitude <= $this->east && $latitude >= $this->south && $latitude <= $this->north;
    }

    /**
     * The part of a ring inside the rectangle (Sutherland-Hodgman). A concave ring may keep zero-width slivers
     * along the edges: fine for an even-odd fill, not for a triangulator that needs a simple polygon.
     *
     * @param list<array{0: float, 1: float}> $ring [longitude, latitude]
     * @return list<array{0: float, 1: float}> empty if nothing is inside
     */
    public function clip(array $ring): array
    {
        foreach ([[0, $this->west, 1.0], [0, $this->east, -1.0], [1, $this->south, 1.0], [1, $this->north, -1.0]] as [$axis, $edge, $sign]) {
            $out = [];
            $count = count($ring);
            for ($i = 0; $i < $count; $i++) {
                $p = $ring[$i];
                $q = $ring[($i + 1) % $count];
                $dp = ($p[$axis] - $edge) * $sign;
                $dq = ($q[$axis] - $edge) * $sign;
                if ($dp >= 0.0) {
                    $out[] = $p;
                }
                if (($dp > 0.0 && $dq < 0.0) || ($dp < 0.0 && $dq > 0.0)) {
                    $t = $dp / ($dp - $dq);
                    $out[] = [$p[0] + ($q[0] - $p[0]) * $t, $p[1] + ($q[1] - $p[1]) * $t];
                }
            }
            $ring = $out;
        }

        return count($ring) < 3 ? [] : $ring;
    }
}
