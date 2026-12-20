<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use PHPolygon\Geometry\HeightfieldGrid;
use PHPolygon\Geometry\HeightfieldHole;
use PHPolygon\Geometry\RegionShape;
use PHPUnit\Framework\TestCase;

/**
 * The point queries of a grid and its holes are hot paths (one call per placement or per vertex, millions per scene), so
 * they are written without per-call allocations. These tests hold them to the straightforward formulation, float for float:
 * the reference below is the query as it was written before, built from the public pieces.
 */
final class HeightfieldQueryEquivalenceTest extends TestCase
{
    private static function terrain(float $x, float $z): float
    {
        return 0.5 * $x + 0.25 * $z + sin($x * 0.3) * cos($z * 0.2) + 0.03 * $x * $z * 0.1;
    }

    /** @return array<string, HeightfieldGrid> */
    private static function grids(): array
    {
        $void = static fn (float $x, float $z): ?float => ($x > 30.0 || ($x >= 8.0 && $x <= 12.0 && $z >= 8.0 && $z <= 14.0)) ? null : self::terrain($x, $z);

        return [
            'plain' => HeightfieldGrid::sample(-20.0, -20.0, 40.0, 40.0, 2.0, self::terrain(...)),
            'masked' => HeightfieldGrid::sample(-20.0, -20.0, 40.0, 40.0, 2.0, $void),
            'best-fit diagonals' => HeightfieldGrid::sample(-20.0, -20.0, 40.0, 40.0, 2.0, self::terrain(...), true),
            'masked best-fit diagonals' => HeightfieldGrid::sample(-20.0, -20.0, 40.0, 40.0, 2.5, $void, true),
        ];
    }

    /** @return list<HeightfieldHole> */
    private static function holes(): array
    {
        return [
            HeightfieldHole::rect(10.0, 10.0, 6.0, 4.0, 0.4),
            HeightfieldHole::circle(-5.0, 12.0, 3.5, 12),
            HeightfieldHole::convex([[20.0, -4.0], [26.0, -2.0], [25.0, 3.0], [19.0, 2.0]]),
        ];
    }

    /** @param list<HeightfieldHole> $holes */
    private static function referenceGroundHeightAt(HeightfieldGrid $g, float $x, float $z, array $holes): ?float
    {
        foreach ($holes as $hole) {
            if (self::referenceSignedDistance($hole, $x, $z) < 0.0) {
                return null;
            }
        }
        $c = $g->cell;
        $pad = 1.0e-4;
        $ia0 = max($g->i0, (int) floor(($x - $pad) / $c));
        $ia1 = min($g->i0 + $g->nx - 1, (int) floor(($x + $pad) / $c));
        $ja0 = max($g->j0, (int) floor(($z - $pad) / $c));
        $ja1 = min($g->j0 + $g->nz - 1, (int) floor(($z + $pad) / $c));
        $best = null;
        for ($ja = $ja0; $ja <= $ja1; $ja++) {
            for ($ia = $ia0; $ia <= $ia1; $ia++) {
                for ($which = 0; $which < 2; $which++) {
                    if (!$g->triangleHasGround($ia, $ja, $which)) {
                        continue;
                    }
                    [$a, $b, $d] = HeightfieldGrid::triangleCorners($ia, $ja, $which, $g->risingAt($ia, $ja));
                    $ax = $a[0] * $c;
                    $az = $a[1] * $c;
                    $bx = $b[0] * $c;
                    $bz = $b[1] * $c;
                    $dx = $d[0] * $c;
                    $dz = $d[1] * $c;
                    $den = ($bz - $dz) * ($ax - $dx) + ($dx - $bx) * ($az - $dz);
                    if (abs($den) < 1e-12) {
                        continue;
                    }
                    $w1 = (($bz - $dz) * ($x - $dx) + ($dx - $bx) * ($z - $dz)) / $den;
                    $w2 = (($dz - $az) * ($x - $dx) + ($ax - $dx) * ($z - $dz)) / $den;
                    $w3 = 1.0 - $w1 - $w2;
                    if ($w1 < -1.0e-6 || $w2 < -1.0e-6 || $w3 < -1.0e-6) {
                        continue;
                    }
                    $y = $w1 * $g->cornerHeight($a[0], $a[1]) + $w2 * $g->cornerHeight($b[0], $b[1]) + $w3 * $g->cornerHeight($d[0], $d[1]);
                    if ($best === null || $y > $best) {
                        $best = $y;
                    }
                }
            }
        }

        return $best;
    }

    private static function referenceSignedDistance(HeightfieldHole $hole, float $x, float $z): float
    {
        $inside = true;
        $nearest = INF;
        $points = $hole->points;
        $n = count($points);
        foreach ($hole->planes() as $i => [$pa, $pb, $pc]) {
            if ($pa * $x + $pb * $z + $pc < 0.0) {
                $inside = false;
            }
            $a = $points[$i];
            $b = $points[($i + 1) % $n];
            $nearest = min($nearest, RegionShape::segmentDistance($x, $z, $a[0], $a[1], $b[0], $b[1]));
        }

        return $inside ? -$nearest : $nearest;
    }

    /** @return list<array{float, float}> a spread of points: random, on cell edges, on corners, on hole outlines */
    private static function probes(): array
    {
        mt_srand(20261220);
        $out = [];
        for ($k = 0; $k < 1500; $k++) {
            $out[] = [mt_rand(-2400, 4400) / 100.0, mt_rand(-2400, 4400) / 100.0];
        }
        for ($k = 0; $k < 200; $k++) {
            // on a cell edge or corner of the 2 m / 2.5 m lattices, exactly and a hair off it
            $e = (mt_rand(0, 1) ? 2.0 : 2.5) * mt_rand(-8, 16);
            $out[] = [$e, mt_rand(-2400, 4400) / 100.0];
            $out[] = [mt_rand(-2400, 4400) / 100.0, $e + 0.00005];
            $out[] = [$e, $e - 0.0002];
        }
        // on and next to the outlines of the holes
        foreach (self::holes() as $hole) {
            foreach ($hole->points as [$px, $pz]) {
                $out[] = [$px, $pz];
                $out[] = [$px + 0.001, $pz];
                $out[] = [$px - 0.001, $pz + 0.001];
            }
            [$minX, $minZ, $maxX, $maxZ] = $hole->bounds();
            $out[] = [($minX + $maxX) / 2.0, ($minZ + $maxZ) / 2.0];
        }
        // outside the grid
        $out[] = [-500.0, 3.0];
        $out[] = [3.0, 900.0];

        return $out;
    }

    public function testGroundHeightAtMatchesTheReferenceFloatForFloat(): void
    {
        $holeSets = [[], self::holes(), [self::holes()[0]]];
        foreach (self::grids() as $name => $grid) {
            foreach ($holeSets as $h => $holes) {
                foreach (self::probes() as [$x, $z]) {
                    $expected = self::referenceGroundHeightAt($grid, $x, $z, $holes);
                    $actual = $grid->groundHeightAt($x, $z, $holes);
                    self::assertSame($expected, $actual, sprintf('%s, hole set %d, at (%s, %s)', $name, $h, $x, $z));
                }
            }
        }
    }

    public function testContainsInteriorIsTheSignOfTheSignedDistance(): void
    {
        foreach (self::holes() as $hole) {
            foreach (self::probes() as [$x, $z]) {
                self::assertSame(
                    self::referenceSignedDistance($hole, $x, $z) < 0.0,
                    $hole->containsInterior($x, $z),
                    sprintf('at (%s, %s)', $x, $z),
                );
                self::assertSame($hole->signedDistance($x, $z) < 0.0, $hole->containsInterior($x, $z));
            }
        }
    }

    public function testBoundsAreTheExtentOfTheCorners(): void
    {
        foreach (self::holes() as $hole) {
            $xs = array_column($hole->points, 0);
            $zs = array_column($hole->points, 1);
            self::assertSame([min($xs), min($zs), max($xs), max($zs)], $hole->bounds());
            self::assertSame($hole->bounds(), $hole->bounds());
        }
    }
}
