<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

use Closure;
use InvalidArgumentException;
use PHPolygon\Math\Vec3;

/**
 * A shed or gable roof over any footprint of grid cells (L shapes, courtyards),
 * produced cell by cell so a building can be roofed, framed or opened up one cell
 * at a time. The height follows one function over the footprint's bounding
 * rectangle, so the cell pieces always meet. For a rectangular building as scene
 * entities see {@see \PHPolygon\Prefab\Roof\RoofBuilder}. Pure data: no registry,
 * no scene.
 *
 * Roof space: u = cell x * cell size, v = cell z * cell size, height above the
 * roof's base (the top of the walls). Points are returned as Vec3(u, height, v);
 * the caller maps u and v into its world - a turned or mirrored mapping is fine,
 * {@see ConvexSolidMesh::prism()} orients the faces itself:
 *
 * ```php
 * foreach ($roof->sheet($x, $z, thickness: 0.15, overhang: 0.25) as [$top, $bottom]) {
 *     $parts[] = ConvexSolidMesh::prism(array_map($toWorld, $top), array_map($toWorld, $bottom));
 * }
 * ```
 *
 * One instance covers one level. A building with set-back storeys makes one per
 * storey from the cells of that storey that nothing stands on.
 */
final class CellRoof
{
    /** Neighbours of a cell as dx, dz: the order {@see gables()} walks them in. */
    private const SIDES = [[0, -1], [0, 1], [-1, 0], [1, 0]];

    /** @var array<string, true> "x:z" */
    private array $cells = [];

    private float $u0 = INF;
    private float $u1 = -INF;
    private float $v0 = INF;
    private float $v1 = -INF;

    /**
     * @param list<array{0: int, 1: int}> $cells the covered cells as x, z
     * @param float $pitch rise per unit of horizontal run
     * @param float $eaveHeight height of the roof surface's low edge above the base
     * @param float $maxRise the ridge or high edge never rises further than this above the eave
     */
    public function __construct(
        array $cells,
        public readonly CellRoofShape $shape,
        public readonly float $cellSize = 1.0,
        public readonly float $pitch = 0.5,
        public readonly float $eaveHeight = 0.0,
        public readonly float $maxRise = INF,
    ) {
        if ($cellSize <= 0.0) {
            throw new InvalidArgumentException('CellRoof: the cell size must be positive.');
        }
        foreach ($cells as [$x, $z]) {
            $this->cells["$x:$z"] = true;
            $this->u0 = min($this->u0, $x * $cellSize);
            $this->u1 = max($this->u1, ($x + 1) * $cellSize);
            $this->v0 = min($this->v0, $z * $cellSize);
            $this->v1 = max($this->v1, ($z + 1) * $cellSize);
        }
    }

    /** Whether this cell is part of the roof. */
    public function covers(int $x, int $z): bool
    {
        return isset($this->cells["$x:$z"]);
    }

    /** Whether a gable roof's ridge runs along u (the footprint is at least as long in u as in v). */
    public function ridgeAlongU(): bool
    {
        return $this->u1 - $this->u0 >= $this->v1 - $this->v0;
    }

    /**
     * Height of the roof surface above the base at a point of roof space; beyond the
     * footprint the slopes continue (an overhang dips under the eave). 0 for a roof
     * without cells.
     */
    public function heightAt(float $u, float $v): float
    {
        if ($this->cells === []) {
            return 0.0;
        }
        if ($this->shape === CellRoofShape::Shed) {
            $span = $this->v1 - $this->v0;

            return $this->eaveHeight + min($this->maxRise, $span * $this->pitch) * ($v - $this->v0) / $span;
        }
        [$across, $from, $to] = $this->ridgeAlongU() ? [$v, $this->v0, $this->v1] : [$u, $this->u0, $this->u1];
        $half = ($to - $from) / 2;

        return $this->eaveHeight + min($this->maxRise, $half * $this->pitch) * (1.0 - abs($across - ($from + $half)) / $half);
    }

    /**
     * The rectangle of a cell in roof space, split where the ridge crosses it, so
     * every piece is one plane. With an overhang the rectangle reaches further on
     * every side $mayOverhang allows.
     *
     * @param (Closure(int, int): bool)|null $mayOverhang asked with the neighbour cell; null = every
     *     neighbour that is not part of this roof. Say false for property lines or higher walls.
     * @return list<array{0: float, 1: float, 2: float, 3: float}> u0, u1, v0, v1
     */
    public function pieces(int $x, int $z, float $overhang = 0.0, ?Closure $mayOverhang = null): array
    {
        $size = $this->cellSize;
        [$u0, $u1, $v0, $v1] = [$x * $size, ($x + 1) * $size, $z * $size, ($z + 1) * $size];
        if ($overhang > 0.0) {
            $free = $mayOverhang ?? fn (int $nx, int $nz): bool => !$this->covers($nx, $nz);
            $u0 -= $free($x - 1, $z) ? $overhang : 0.0;
            $u1 += $free($x + 1, $z) ? $overhang : 0.0;
            $v0 -= $free($x, $z - 1) ? $overhang : 0.0;
            $v1 += $free($x, $z + 1) ? $overhang : 0.0;
        }
        if ($this->shape !== CellRoofShape::Gable || $this->cells === []) {
            return [[$u0, $u1, $v0, $v1]];
        }
        if ($this->ridgeAlongU()) {
            $ridge = ($this->v0 + $this->v1) / 2;

            return $ridge > $v0 + 0.01 && $ridge < $v1 - 0.01
                ? [[$u0, $u1, $v0, $ridge], [$u0, $u1, $ridge, $v1]]
                : [[$u0, $u1, $v0, $v1]];
        }
        $ridge = ($this->u0 + $this->u1) / 2;

        return $ridge > $u0 + 0.01 && $ridge < $u1 - 0.01
            ? [[$u0, $ridge, $v0, $v1], [$ridge, $u1, $v0, $v1]]
            : [[$u0, $u1, $v0, $v1]];
    }

    /**
     * The side of a cell towards neighbour (x + $dx, z + $dz), split at the ridge.
     *
     * @return list<array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}> segments as two u, v points
     */
    public function edge(int $x, int $z, int $dx, int $dz): array
    {
        $size = $this->cellSize;
        $segments = [];
        foreach ($this->pieces($x, $z) as [$u0, $u1, $v0, $v1]) {
            if ($dx !== 0) {
                $u = ($x + ($dx > 0 ? 1 : 0)) * $size;
                if ($u >= $u0 - 1e-6 && $u <= $u1 + 1e-6) {
                    $segments[] = [[$u, $v0], [$u, $v1]];
                }
            } else {
                $v = ($z + ($dz > 0 ? 1 : 0)) * $size;
                if ($v >= $v0 - 1e-6 && $v <= $v1 + 1e-6) {
                    $segments[] = [[$u0, $v], [$u1, $v]];
                }
            }
        }

        return $segments;
    }

    /**
     * The roof skin of a cell as prism bodies: per piece the upper and the lower
     * outline. The underside lies on the roof surface, the top $thickness above it.
     * Empty for a cell outside the roof.
     *
     * @param (Closure(int, int): bool)|null $mayOverhang see {@see pieces()}
     * @return list<array{0: list<Vec3>, 1: list<Vec3>}> top and bottom, Vec3(u, height, v)
     */
    public function sheet(int $x, int $z, float $thickness, float $overhang = 0.0, ?Closure $mayOverhang = null): array
    {
        if (!$this->covers($x, $z)) {
            return [];
        }
        $bodies = [];
        foreach ($this->pieces($x, $z, $overhang, $mayOverhang) as [$u0, $u1, $v0, $v1]) {
            $top = [];
            $bottom = [];
            foreach ([[$u0, $v0], [$u1, $v0], [$u1, $v1], [$u0, $v1]] as [$u, $v]) {
                $height = $this->heightAt($u, $v) + $thickness;
                $top[] = new Vec3($u, $height, $v);
                $bottom[] = new Vec3($u, $height - $thickness, $v);
            }
            $bodies[] = [$top, $bottom];
        }

        return $bodies;
    }

    /**
     * The walls between the base and the roof surface on the sides of a cell that
     * border no other cell of this roof - the gable triangles and the high wall of a
     * shed roof - as prism bodies, set inwards by $thickness.
     *
     * @param float $minHeight a segment that stays this low at both ends gets no wall
     * @return list<array{0: list<Vec3>, 1: list<Vec3>}> top and bottom, Vec3(u, height, v)
     */
    public function gables(int $x, int $z, float $thickness, float $minHeight = 0.01): array
    {
        if (!$this->covers($x, $z)) {
            return [];
        }
        $walls = [];
        foreach (self::SIDES as [$dx, $dz]) {
            if ($this->covers($x + $dx, $z + $dz)) {
                continue;
            }
            foreach ($this->edge($x, $z, $dx, $dz) as [$a, $b]) {
                $ha = $this->heightAt($a[0], $a[1]);
                $hb = $this->heightAt($b[0], $b[1]);
                if ($ha <= $minHeight && $hb <= $minHeight) {
                    continue;
                }
                $outline = [
                    [$a[0], $a[1], $ha],
                    [$b[0], $b[1], $hb],
                    [$b[0] - $dx * $thickness, $b[1] - $dz * $thickness, $hb],
                    [$a[0] - $dx * $thickness, $a[1] - $dz * $thickness, $ha],
                ];
                $walls[] = [
                    array_map(static fn (array $p): Vec3 => new Vec3($p[0], $p[2], $p[1]), $outline),
                    array_map(static fn (array $p): Vec3 => new Vec3($p[0], 0.0, $p[1]), $outline),
                ];
            }
        }

        return $walls;
    }

    /**
     * The open timber frame of a cell, as beams for {@see BeamMesh}: rafters down
     * the slope, a purlin at each end of it and a post under the middle of a purlin
     * that is high enough. Empty for a cell outside the roof.
     *
     * @return list<array{0: Vec3, 1: Vec3, 2: float}> from, to (Vec3(u, height, v)), cross-section
     */
    public function framing(int $x, int $z, CellRoofFraming $framing = new CellRoofFraming()): array
    {
        if (!$this->covers($x, $z)) {
            return [];
        }
        $slopeAlongV = $this->shape === CellRoofShape::Shed || $this->ridgeAlongU();
        $beams = [];
        foreach ($this->pieces($x, $z) as [$u0, $u1, $v0, $v1]) {
            // across: along the slope (a rafter's run); along: from rafter to rafter.
            [$a0, $a1, $r0, $r1] = $slopeAlongV ? [$v0, $v1, $u0, $u1] : [$u0, $u1, $v0, $v1];
            $lift = function (float $across, float $along, float $below = 0.0) use ($slopeAlongV, $framing): Vec3 {
                [$u, $v] = $slopeAlongV ? [$along, $across] : [$across, $along];

                return new Vec3($u, max($framing->minHeight, $this->heightAt($u, $v) - $below), $v);
            };
            foreach ($framing->rafters as $share) {
                $along = $r0 + ($r1 - $r0) * $share;
                $beams[] = [$lift($a0, $along), $lift($a1, $along), $framing->rafterSize];
            }
            foreach ([$a0, $a1] as $across) {
                $beams[] = [
                    $lift($across, $r0 + $framing->purlinInset, $framing->purlinDrop),
                    $lift($across, $r1 - $framing->purlinInset, $framing->purlinDrop),
                    $framing->purlinSize,
                ];
                $head = $lift($across, ($r0 + $r1) / 2, $framing->purlinDrop);
                if ($head->y > $framing->minPostHeight) {
                    $beams[] = [new Vec3($head->x, 0.0, $head->z), $head, $framing->postSize];
                }
            }
        }

        return $beams;
    }
}
