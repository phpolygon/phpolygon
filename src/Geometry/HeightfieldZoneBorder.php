<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

/**
 * A smooth border between two zones of a {@see HeightfieldGround}: a scalar value on every lattice corner, positive on
 * one side and negative on the other, and the border runs where the value, interpolated across each triangle, is zero.
 *
 * Without it a zone border follows triangle edges (a triangle is one zone, by its centroid), so a diagonal border
 * comes out as steps one cell high. With it the triangles the border crosses are cut along the iso-line into a piece
 * of each zone: the border is a polyline of at most one segment per triangle, exactly on the field's zero line,
 * and both zone meshes share its points, so there is no gap between them.
 *
 * Only triangles whose zone function answers one of the two names are cut (a third zone, e.g. a void, keeps its own
 * outline). The value closure must give the same number for a corner whichever tile asks, so tiles agree on the border.
 */
final class HeightfieldZoneBorder
{
    /**
     * @param string $positive zone name where the value is above 0
     * @param string $negative zone name where it is below 0
     * @param \Closure(int, int): float $value value at lattice corner (i, j), i.e. at (i x cell, j x cell)
     * @param string $key a string that changes whenever the value function does, for {@see HeightfieldGround::contentKey()}
     */
    public function __construct(
        public readonly string $positive,
        public readonly string $negative,
        private readonly \Closure $value,
        public readonly string $key = '',
    ) {}

    public function valueAt(int $i, int $j): float
    {
        return ($this->value)($i, $j);
    }

    /**
     * A border smoothed out of a yes/no lattice: the value at a corner is the share of "positive" corners in the
     * (2 r + 1) square round it, minus a half, so the border runs where positive and negative corners balance.
     * A staircase of the binary lattice becomes a gently curving line (radius 2: about two cells of reach).
     *
     * A corner without ground (the sea beyond an island, a void, a hole in a masked grid) answers null and is left out
     * of the share, so the coast does not drag the border towards one zone. Where the counted corners split exactly in
     * half, the corner itself decides.
     *
     * @param \Closure(int, int): ?bool $positiveAt is the corner (i, j) on the positive side; null = no ground there
     */
    public static function smoothed(string $positive, string $negative, \Closure $positiveAt, int $radius = 2, string $key = ''): self
    {
        if ($radius < 1) {
            throw new \InvalidArgumentException('HeightfieldZoneBorder: radius must be at least 1');
        }
        /** @var array<string, float> $memo */
        $memo = [];
        $value = static function (int $i, int $j) use ($positiveAt, $radius, &$memo): float {
            $k = $i . ':' . $j;
            if (isset($memo[$k])) {
                return $memo[$k];
            }
            $n = 0;
            $yes = 0;
            for ($dj = -$radius; $dj <= $radius; $dj++) {
                for ($di = -$radius; $di <= $radius; $di++) {
                    $side = $positiveAt($i + $di, $j + $dj);
                    if ($side !== null) {
                        $n++;
                        $yes += $side ? 1 : 0;
                    }
                }
            }
            if ($n > 0 && 2 * $yes !== $n) {
                return $memo[$k] = $yes / $n - 0.5;
            }

            // An exact tie (or nothing to count) would put the iso-line through the corner: nudge it off.
            return $memo[$k] = $positiveAt($i, $j) === true ? 0.001 : -0.001;
        };

        return new self($positive, $negative, $value, $key . ':smooth' . $radius);
    }
}
