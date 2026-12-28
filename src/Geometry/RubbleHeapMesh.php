<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

use InvalidArgumentException;
use PHPolygon\Math\Rng;

/**
 * Seeded heap of demolition rubble: a low irregular mound with broken blocks, slab fragments and a few beams
 * lying on it.
 *
 * Frame: the heap is centred on the origin and y = 0 is the ground. No vertex lies farther than $radius from the
 * Y axis or higher than $height; pieces at the rim sink slightly below the ground. The mound has no underside.
 *
 * {@see parts()} returns mound, blocks, slabs and beams separately (own materials), {@see generate()} merges
 * them: about 690 triangles with the default counts. Every part draws from its own {@see Rng} stream, so changing
 * one count leaves the other parts where they were. Pure and deterministic, safe in a worker thread; a game
 * generates a few seeds once and instances them.
 */
final class RubbleHeapMesh
{
    /** Height of the bare mound relative to the heap; the pieces on top fill the rest. */
    private const MOUND = 0.72;

    public static function generate(
        float $radius,
        float $height,
        int $seed = 0,
        int $blocks = 28,
        int $slabs = 8,
        int $beams = 4,
        int $segments = 16,
        int $rings = 4,
        float $uvScale = 1.0,
    ): MeshData {
        return MeshData::merge(...array_values(
            self::parts($radius, $height, $seed, $blocks, $slabs, $beams, $segments, $rings, $uvScale),
        ));
    }

    /** @return array{mound: MeshData, blocks: MeshData, slabs: MeshData, beams: MeshData} */
    public static function parts(
        float $radius,
        float $height,
        int $seed = 0,
        int $blocks = 28,
        int $slabs = 8,
        int $beams = 4,
        int $segments = 16,
        int $rings = 4,
        float $uvScale = 1.0,
    ): array {
        if ($radius <= 0.0 || $height <= 0.0) {
            throw new InvalidArgumentException('Radius and height of a rubble heap must be positive.');
        }
        $rng = new Rng($seed);
        $segments = max(5, $segments);
        $rings = max(2, $rings);
        $grid = self::moundGrid($radius, $height, $rng->derive('mound'), $segments, $rings);
        // Pieces are sized by the radius, but a flat heap gets smaller ones.
        $size = min($radius, $height * 2.0);

        return [
            'mound' => self::mound($grid, $uvScale),
            'blocks' => self::blocks($grid, $radius, $height, $size, $rng->derive('blocks'), $blocks, $uvScale),
            'slabs' => self::slabs($grid, $radius, $height, $size, $rng->derive('slabs'), $slabs, $uvScale),
            'beams' => self::beams($grid, $radius, $height, $size, $rng->derive('beams'), $beams, $uvScale),
        ];
    }

    /**
     * Ring vertices from the centre (ring 0) to the rim on the ground (last ring): `$grid[ring][segment]`.
     *
     * @return list<list<array{float, float, float}>>
     */
    private static function moundGrid(float $radius, float $height, Rng $rng, int $segments, int $rings): array
    {
        $rim = [];
        for ($s = 0; $s < $segments; $s++) {
            $rim[] = $radius * (0.82 + 0.18 * $rng->float());
        }
        $peak = self::MOUND * $height;
        $grid = [array_fill(0, $segments, [0.0, $peak, 0.0])];
        for ($k = 1; $k <= $rings; $k++) {
            $t = $k / $rings;
            $ring = [];
            for ($s = 0; $s < $segments; $s++) {
                $angle = 2.0 * M_PI * $s / $segments;
                $y = $k === $rings ? 0.0 : $peak * (1.0 - $t * $t) * (0.8 + 0.3 * $rng->float());
                $ring[] = [cos($angle) * $rim[$s] * $t, min($y, $height), sin($angle) * $rim[$s] * $t];
            }
            $grid[] = $ring;
        }

        return $grid;
    }

    /** @param list<list<array{float, float, float}>> $grid */
    private static function mound(array $grid, float $uvScale): MeshData
    {
        $acc = new MeshAccumulator($uvScale);
        $up = [0.0, 1.0, 0.0];
        $segments = count($grid[0]);
        for ($k = 1, $rings = count($grid); $k < $rings; $k++) {
            for ($s = 0; $s < $segments; $s++) {
                $n = ($s + 1) % $segments;
                if ($k === 1) {
                    $acc->fan([$grid[0][0], $grid[1][$s], $grid[1][$n]], $up);
                } else {
                    $acc->fan([$grid[$k - 1][$s], $grid[$k][$s], $grid[$k][$n]], $up);
                    $acc->fan([$grid[$k - 1][$s], $grid[$k][$n], $grid[$k - 1][$n]], $up);
                }
            }
        }

        return $acc->build()->withComputedTangents();
    }

    /**
     * A point on the mound: `$around` in [0, 1) turns, `$out` in [0, 1] from centre to rim.
     *
     * @param list<list<array{float, float, float}>> $grid
     * @return array{float, float, float}
     */
    private static function surface(array $grid, float $around, float $out): array
    {
        $segments = count($grid[0]);
        $rings = count($grid) - 1;
        $s = (int) ($around * $segments) % $segments;
        $sf = $around * $segments - floor($around * $segments);
        $k = min($rings - 1, (int) ($out * $rings));
        $kf = $out * $rings - $k;
        $n = ($s + 1) % $segments;

        $point = [0.0, 0.0, 0.0];
        for ($axis = 0; $axis < 3; $axis++) {
            $inner = $grid[$k][$s][$axis] * (1.0 - $sf) + $grid[$k][$n][$axis] * $sf;
            $outer = $grid[$k + 1][$s][$axis] * (1.0 - $sf) + $grid[$k + 1][$n][$axis] * $sf;
            $point[$axis] = $inner * (1.0 - $kf) + $outer * $kf;
        }

        return $point;
    }

    /** @param list<list<array{float, float, float}>> $grid */
    private static function blocks(array $grid, float $radius, float $height, float $size, Rng $rng, int $count, float $uvScale): MeshData
    {
        $acc = new MeshAccumulator($uvScale);
        for ($i = 0; $i < $count; $i++) {
            $edge = $size * (0.09 + 0.13 * $rng->float());
            $half = [$edge * 0.5, $edge * (0.25 + 0.2 * $rng->float()), $edge * (0.3 + 0.25 * $rng->float())];
            $corners = [];
            foreach (self::BOX_CORNERS as $sign) {
                $corners[] = [
                    $sign[0] * $half[0] * (0.6 + 0.4 * $rng->float()),
                    $sign[1] * $half[1] * (0.6 + 0.4 * $rng->float()),
                    $sign[2] * $half[2] * (0.6 + 0.4 * $rng->float()),
                ];
            }
            // The first block crowns the heap, the others spread with more of them near the middle.
            $out = $i === 0 ? 0.0 : $rng->float() * 0.95;
            self::place($acc, $corners, self::BOX_FACES, $grid, $rng->float(), $out, self::rotation($rng, 0.6), $half[1] * 0.4, $radius, $height);
        }

        return $acc->build()->withComputedTangents();
    }

    /**
     * Flat fragments with an irregular outline.
     *
     * @param list<list<array{float, float, float}>> $grid
     */
    private static function slabs(array $grid, float $radius, float $height, float $size, Rng $rng, int $count, float $uvScale): MeshData
    {
        $acc = new MeshAccumulator($uvScale);
        for ($i = 0; $i < $count; $i++) {
            $reach = $size * (0.12 + 0.14 * $rng->float());
            $half = $size * (0.018 + 0.018 * $rng->float());
            $sides = $rng->int(5, 7);
            $corners = [];
            for ($k = 0; $k < $sides; $k++) {
                $angle = 2.0 * M_PI * ($k + 0.6 * $rng->float()) / $sides;
                $r = $reach * (0.55 + 0.45 * $rng->float());
                $corners[] = [cos($angle) * $r, -$half, sin($angle) * $r];
                $corners[] = [cos($angle) * $r, $half, sin($angle) * $r];
            }
            $bottom = $sides * 2;
            $corners[] = [0.0, -$half, 0.0];
            $corners[] = [0.0, $half, 0.0];
            $faces = [];
            for ($k = 0; $k < $sides; $k++) {
                $a = $k * 2;
                $b = (($k + 1) % $sides) * 2;
                $mid = 2.0 * M_PI * ($k + 0.5) / $sides;
                $faces[] = [[$a, $b, $b + 1, $a + 1], [cos($mid), 0.0, sin($mid)]];
                $faces[] = [[$bottom + 1, $a + 1, $b + 1], [0.0, 1.0, 0.0]];
                $faces[] = [[$bottom, $a, $b], [0.0, -1.0, 0.0]];
            }
            self::place($acc, $corners, $faces, $grid, $rng->float(), 0.15 + 0.8 * $rng->float(), self::rotation($rng, 0.35), $half * 0.6, $radius, $height);
        }

        return $acc->build()->withComputedTangents();
    }

    /**
     * Square timbers or steel sections with ragged ends.
     *
     * @param list<list<array{float, float, float}>> $grid
     */
    private static function beams(array $grid, float $radius, float $height, float $size, Rng $rng, int $count, float $uvScale): MeshData
    {
        $acc = new MeshAccumulator($uvScale);
        for ($i = 0; $i < $count; $i++) {
            $long = $size * (0.3 + 0.18 * $rng->float());
            $thick = $size * (0.02 + 0.012 * $rng->float());
            $corners = [];
            foreach (self::BOX_CORNERS as $sign) {
                $corners[] = [$sign[0] * $long * (0.85 + 0.15 * $rng->float()), $sign[1] * $thick, $sign[2] * $thick];
            }
            self::place($acc, $corners, self::BOX_FACES, $grid, $rng->float(), 0.2 + 0.5 * $rng->float(), self::rotation($rng, 0.3), $thick * 0.3, $radius, $height);
        }

        return $acc->build()->withComputedTangents();
    }

    /**
     * Height of the mound under (x, z), 0 beyond its rim.
     *
     * @param list<list<array{float, float, float}>> $grid
     */
    private static function groundAt(array $grid, float $x, float $z): float
    {
        $segments = count($grid[0]);
        $turns = atan2($z, $x) / (2.0 * M_PI);
        $s = (int) (($turns - floor($turns)) * $segments) % $segments;
        $n = ($s + 1) % $segments;
        for ($k = 1, $rings = count($grid); $k < $rings; $k++) {
            $triangles = $k === 1
                ? [[$grid[0][0], $grid[1][$s], $grid[1][$n]]]
                : [[$grid[$k - 1][$s], $grid[$k][$s], $grid[$k][$n]], [$grid[$k - 1][$s], $grid[$k][$n], $grid[$k - 1][$n]]];
            foreach ($triangles as [$a, $b, $c]) {
                $det = ($b[2] - $c[2]) * ($a[0] - $c[0]) + ($c[0] - $b[0]) * ($a[2] - $c[2]);
                $u = (($b[2] - $c[2]) * ($x - $c[0]) + ($c[0] - $b[0]) * ($z - $c[2])) / $det;
                $w = (($c[2] - $a[2]) * ($x - $c[0]) + ($a[0] - $c[0]) * ($z - $c[2])) / $det;
                if ($u >= -1e-9 && $w >= -1e-9 && $u + $w <= 1.0 + 1e-9) {
                    return $u * $a[1] + $w * $b[1] + (1.0 - $u - $w) * $c[1];
                }
            }
        }

        return 0.0;
    }

    private const BOX_CORNERS = [
        [-1, -1, -1], [1, -1, -1], [1, 1, -1], [-1, 1, -1],
        [-1, -1, 1], [1, -1, 1], [1, 1, 1], [-1, 1, 1],
    ];

    /** Corner indices and outward direction of the six faces of {@see BOX_CORNERS}. */
    private const BOX_FACES = [
        [[1, 2, 6, 5], [1.0, 0.0, 0.0]],
        [[0, 4, 7, 3], [-1.0, 0.0, 0.0]],
        [[3, 7, 6, 2], [0.0, 1.0, 0.0]],
        [[0, 1, 5, 4], [0.0, -1.0, 0.0]],
        [[4, 5, 6, 7], [0.0, 0.0, 1.0]],
        [[0, 3, 2, 1], [0.0, 0.0, -1.0]],
    ];

    /**
     * Random yaw with a tilt of at most `$tilt` radians about X and Z, as the images of the three axes.
     *
     * @return array{array{float, float, float}, array{float, float, float}, array{float, float, float}}
     */
    private static function rotation(Rng $rng, float $tilt): array
    {
        $yaw = 2.0 * M_PI * $rng->float();
        $pitch = $tilt * (2.0 * $rng->float() - 1.0);
        $roll = $tilt * (2.0 * $rng->float() - 1.0);
        [$cy, $sy] = [cos($yaw), sin($yaw)];
        [$cp, $sp] = [cos($pitch), sin($pitch)];
        [$cr, $sr] = [cos($roll), sin($roll)];

        // Ry(yaw) * Rx(pitch) * Rz(roll), column by column.
        return [
            [$cy * $cr + $sy * $sp * $sr, $cp * $sr, -$sy * $cr + $cy * $sp * $sr],
            [-$cy * $sr + $sy * $sp * $cr, $cp * $cr, $sy * $sr + $cy * $sp * $cr],
            [$sy * $cp, -$sp, $cy * $cp],
        ];
    }

    /**
     * Turns a solid, lays it along the slope at (around, out) of the mound, keeps it inside the radius and under
     * the height, and lowers it until it reaches `$sink` into the mound.
     *
     * @param list<array{float, float, float}> $corners around the piece's own centre
     * @param list<array{0: list<int>, 1: array{float, float, float}}> $faces corner indices and outward direction
     * @param list<list<array{float, float, float}>> $grid
     * @param array{array{float, float, float}, array{float, float, float}, array{float, float, float}} $axes
     */
    private static function place(MeshAccumulator $acc, array $corners, array $faces, array $grid, float $around, float $out, array $axes, float $sink, float $radius, float $height): void
    {
        $centre = self::surface($grid, $around, $out);
        $inner = self::surface($grid, $around, max(0.0, $out - 0.1));
        $outer = self::surface($grid, $around, min(1.0, $out + 0.1));
        $slope = atan2($inner[1] - $outer[1], hypot($outer[0] - $inner[0], $outer[2] - $inner[2]));
        $heading = atan2($centre[2], $centre[0]);
        // Tip "up" outwards by the slope, then express every corner in the tipped frame.
        $axes = [
            self::tip($axes[0], $heading, $slope),
            self::tip($axes[1], $heading, $slope),
            self::tip($axes[2], $heading, $slope),
        ];
        $turned = [];
        foreach ($corners as $corner) {
            $turned[] = self::turn($axes, $corner);
        }
        $reach = 0.0;
        $tall = 0.0;
        foreach ($turned as $p) {
            $reach = max($reach, hypot($p[0], $p[2]));
            $tall = max($tall, abs($p[1]));
        }
        // A piece too big for the heap shrinks to fit.
        $scale = min(1.0, $radius / max($reach, 1e-9), $height / max(2.0 * $tall, 1e-9));
        $reach *= $scale;
        $distance = hypot($centre[0], $centre[2]);
        $limit = max(0.0, $radius - $reach) * (1.0 - 1e-12);
        if ($distance > $limit) {
            $centre[0] *= $limit / $distance;
            $centre[2] *= $limit / $distance;
        }

        // Rest it: the corner closest to the mound ends up `$sink` below the surface.
        $gap = INF;
        $top = -INF;
        foreach ($turned as $p) {
            $x = $centre[0] + $p[0] * $scale;
            $z = $centre[2] + $p[2] * $scale;
            $gap = min($gap, $p[1] * $scale - self::groundAt($grid, $x, $z));
            $top = max($top, $p[1] * $scale);
        }
        $y = min(-$gap - $sink, $height - $top);

        $world = [];
        foreach ($turned as $p) {
            $world[] = [$centre[0] + $p[0] * $scale, min($height, $y + $p[1] * $scale), $centre[2] + $p[2] * $scale];
        }
        foreach ($faces as [$indices, $outward]) {
            $poly = [];
            foreach ($indices as $index) {
                $poly[] = $world[$index];
            }
            $acc->fan($poly, self::turn($axes, $outward));
        }
    }

    /**
     * Rotates a vector by `$slope` about the horizontal axis across `$heading`, so that +Y leans towards it.
     *
     * @param array{float, float, float} $p
     * @return array{float, float, float}
     */
    private static function tip(array $p, float $heading, float $slope): array
    {
        [$kx, $kz, $cos, $sin] = [sin($heading), -cos($heading), cos($slope), sin($slope)];
        $along = ($kx * $p[0] + $kz * $p[2]) * (1.0 - $cos);

        return [
            $p[0] * $cos - $kz * $p[1] * $sin + $kx * $along,
            $p[1] * $cos + ($kz * $p[0] - $kx * $p[2]) * $sin,
            $p[2] * $cos + $kx * $p[1] * $sin + $kz * $along,
        ];
    }

    /**
     * @param array{array{float, float, float}, array{float, float, float}, array{float, float, float}} $axes
     * @param array{float, float, float} $p
     * @return array{float, float, float}
     */
    private static function turn(array $axes, array $p): array
    {
        return [
            $axes[0][0] * $p[0] + $axes[1][0] * $p[1] + $axes[2][0] * $p[2],
            $axes[0][1] * $p[0] + $axes[1][1] * $p[1] + $axes[2][1] * $p[2],
            $axes[0][2] * $p[0] + $axes[1][2] * $p[1] + $axes[2][2] * $p[2],
        ];
    }
}
