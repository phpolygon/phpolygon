<?php

declare(strict_types=1);

namespace PHPolygon\Math;

/**
 * A path of straight pieces, measured by the distance along it. Immutable; zero-length
 * pieces are left out. A closed circuit repeats its first point at the end.
 */
final class Polyline
{
    /** @var list<array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}> */
    private array $segments = [];

    private float $length = 0.0;

    private readonly Vec3 $start;

    /** @param array<int, float|int> $flat x, y, z per point */
    public function __construct(array $flat)
    {
        $p = array_values($flat);
        $this->start = count($p) >= 3 ? new Vec3((float) $p[0], (float) $p[1], (float) $p[2]) : Vec3::zero();
        for ($i = 0, $n = count($p) - 5; $i < $n; $i += 3) {
            $x = (float) $p[$i];
            $y = (float) $p[$i + 1];
            $z = (float) $p[$i + 2];
            $dx = (float) ($p[$i + 3] ?? $x) - $x;
            $dy = (float) ($p[$i + 4] ?? $y) - $y;
            $dz = (float) ($p[$i + 5] ?? $z) - $z;
            $len = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
            if ($len >= 1e-9) {
                $this->segments[] = [$x, $y, $z, $dx / $len, $dy / $len, $dz / $len, $len];
                $this->length += $len;
            }
        }
    }

    /**
     * @param list<Vec3> $points
     * @return list<float>
     */
    public static function flatten(array $points): array
    {
        $flat = [];
        foreach ($points as $p) {
            $flat[] = $p->x;
            $flat[] = $p->y;
            $flat[] = $p->z;
        }

        return $flat;
    }

    public function length(): float
    {
        return $this->length;
    }

    /**
     * The pieces as [start x, y, z, unit dx, dy, dz, length].
     *
     * @return list<array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}>
     */
    public function segments(): array
    {
        return $this->segments;
    }

    /**
     * Point and unit direction at a distance along the path (clamped to its ends).
     *
     * @return array{0: Vec3, 1: Vec3}
     */
    public function sample(float $distance): array
    {
        if ($this->segments === []) {
            return [$this->start, new Vec3(0.0, 0.0, 1.0)];
        }
        $left = max(0.0, $distance);
        $last = count($this->segments) - 1;
        foreach ($this->segments as $i => [$x, $y, $z, $dx, $dy, $dz, $len]) {
            if ($left <= $len || $i === $last) {
                $t = min($len, $left);

                return [new Vec3($x + $dx * $t, $y + $dy * $t, $z + $dz * $t), new Vec3($dx, $dy, $dz)];
            }
            $left -= $len;
        }

        return [$this->start, new Vec3(0.0, 0.0, 1.0)];
    }
}
