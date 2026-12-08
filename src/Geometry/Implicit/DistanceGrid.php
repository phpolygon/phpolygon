<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Implicit;

use PHPolygon\Geometry\TubeStation;
use PHPolygon\Math\Vec3;

/**
 * A sampled signed distance field (negative = inside) on a regular lattice, the
 * input of {@see SurfaceNets}. Shapes are added where they are – only the
 * lattice points near a shape are touched – and fields over the SAME lattice
 * can be blended ({@see smoothUnion()}) or joined hard ({@see union()}), which
 * is how separate masses grow into one skin without seams.
 *
 * Points no shape reached read as {@see OUTSIDE}.
 */
final class DistanceGrid
{
    public const float OUTSIDE = 1.0;

    /** @var array<int, float> sparse: index => distance */
    private array $values = [];

    public readonly int $nx;
    public readonly int $ny;
    public readonly int $nz;

    public function __construct(
        public readonly Vec3 $origin,
        Vec3 $max,
        public readonly float $cell,
    ) {
        if ($cell <= 0.0) {
            throw new \InvalidArgumentException('DistanceGrid: cell size must be positive');
        }
        $this->nx = (int) ceil(($max->x - $origin->x) / $cell) + 1;
        $this->ny = (int) ceil(($max->y - $origin->y) / $cell) + 1;
        $this->nz = (int) ceil(($max->z - $origin->z) / $cell) + 1;
    }

    /** An empty field over the same lattice. */
    public function blank(): self
    {
        $copy = clone $this;
        $copy->values = [];

        return $copy;
    }

    public function at(int $i, int $j, int $k): float
    {
        return $this->values[($k * $this->ny + $j) * $this->nx + $i] ?? self::OUTSIDE;
    }

    /** @return array<int, float> index => distance, index = (k·ny + j)·nx + i */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * Add the tube through $stations (as {@see \PHPolygon\Geometry\TubeLoftMesh}
     * would skin it, rounded at both ends). $up fixes the roll of the sections.
     *
     * @param list<TubeStation> $stations
     */
    public function addTube(array $stations, Vec3 $up): void
    {
        $count = count($stations);
        if ($count < 2) {
            throw new \InvalidArgumentException('DistanceGrid: a tube needs at least two stations');
        }
        for ($s = 0; $s + 1 < $count; $s++) {
            $this->addSegment($stations[$s], $stations[$s + 1], $up);
        }
    }

    private function addSegment(TubeStation $a, TubeStation $b, Vec3 $up): void
    {
        $ab = $b->center->sub($a->center);
        $length = $ab->length();
        if ($length < 1e-9) {
            return;
        }
        $t = $ab->mul(1.0 / $length);
        $n = $up->sub($t->mul($t->dot($up)));
        if ($n->length() < 1e-6) {
            throw new \InvalidArgumentException('DistanceGrid: the up vector runs along the tube');
        }
        $n = $n->normalize();
        $side = $t->cross($n);

        $reach = max($a->sidePos, $a->sideNeg, $a->up, $a->down, $b->sidePos, $b->sideNeg, $b->up, $b->down)
            * (1.0 + $a->boxiness * 0.45) + 3.0 * $this->cell + 0.006;
        $from = [];
        $to = [];
        foreach (['x' => $this->nx, 'y' => $this->ny, 'z' => $this->nz] as $axis => $size) {
            $low = min($a->center->{$axis}, $b->center->{$axis}) - $reach;
            $high = max($a->center->{$axis}, $b->center->{$axis}) + $reach;
            $from[] = max(0, (int) floor(($low - $this->origin->{$axis}) / $this->cell));
            $to[] = min($size - 1, (int) ceil(($high - $this->origin->{$axis}) / $this->cell));
        }

        for ($k = $from[2]; $k <= $to[2]; $k++) {
            $pz = $this->origin->z + $k * $this->cell - $a->center->z;
            for ($j = $from[1]; $j <= $to[1]; $j++) {
                $py = $this->origin->y + $j * $this->cell - $a->center->y;
                for ($i = $from[0]; $i <= $to[0]; $i++) {
                    $px = $this->origin->x + $i * $this->cell - $a->center->x;
                    $along = $px * $t->x + $py * $t->y + $pz * $t->z;
                    $f = max(0.0, min(1.0, $along / $length));
                    $over = $along - $f * $length;
                    $x = $px * $side->x + $py * $side->y + $pz * $side->z;
                    $y = $px * $n->x + $py * $n->y + $pz * $n->z;
                    $rx = $x >= 0.0
                        ? $a->sidePos + ($b->sidePos - $a->sidePos) * $f
                        : $a->sideNeg + ($b->sideNeg - $a->sideNeg) * $f;
                    $ry = $y >= 0.0
                        ? $a->up + ($b->up - $a->up) * $f
                        : $a->down + ($b->down - $a->down) * $f;
                    $rx = max(1e-5, $rx);
                    $ry = max(1e-5, $ry);
                    $box = $a->boxiness + ($b->boxiness - $a->boxiness) * $f;
                    if ($box > 0.0) {
                        $p = 2.0 / (1.0 - min(0.9, $box));
                        $cross = (abs($x / $rx) ** $p + abs($y / $ry) ** $p) ** (1.0 / $p);
                    } else {
                        $cross = sqrt(($x / $rx) ** 2 + ($y / $ry) ** 2);
                    }
                    $rz = min($rx, $ry);
                    $q = sqrt($cross * $cross + ($over / $rz) ** 2);
                    $d = ($q - 1.0) * $rz;
                    $index = ($k * $this->ny + $j) * $this->nx + $i;
                    if ($d < ($this->values[$index] ?? self::OUTSIDE)) {
                        $this->values[$index] = $d;
                    }
                }
            }
        }
    }

    /** Join another field of the same lattice, keeping the nearer surface (a hard union). */
    public function union(self $other): void
    {
        foreach ($other->values as $index => $d) {
            if ($d < ($this->values[$index] ?? self::OUTSIDE)) {
                $this->values[$index] = $d;
            }
        }
    }

    /** Join another field with a fillet of about $radius where the two meet. */
    public function smoothUnion(self $other, float $radius): void
    {
        if ($radius <= 0.0) {
            $this->union($other);
            return;
        }
        foreach ($other->values as $index => $b) {
            $a = $this->values[$index] ?? self::OUTSIDE;
            $h = max(0.0, $radius - abs($a - $b)) / $radius;
            $this->values[$index] = min($a, $b) - $h * $h * $radius * 0.25;
        }
    }
}
