<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use PHPolygon\Geometry\HeightfieldGrid;
use PHPolygon\Geometry\HeightfieldGround;
use PHPolygon\Geometry\HeightfieldZoneBorder;
use PHPolygon\Geometry\MeshCleanup;
use PHPolygon\Geometry\MeshData;
use PHPUnit\Framework\TestCase;

/** A zone border that runs at an angle to the lattice: steps by default, the exact iso-line with a HeightfieldZoneBorder. */
final class HeightfieldZoneBorderTest extends TestCase
{
    private const float LINE = 31.7; // the border: x + z = LINE

    private static function grid(): HeightfieldGrid
    {
        return HeightfieldGrid::sample(0.0, 0.0, 40.0, 40.0, 2.0, static fn (float $x, float $z): float => 0.05 * $x + 0.03 * sin($z * 0.2));
    }

    private static function zone(): \Closure
    {
        return static fn (float $x, float $z): string => $x + $z > self::LINE ? 'sand' : 'grass';
    }

    private static function border(): HeightfieldZoneBorder
    {
        return new HeightfieldZoneBorder('sand', 'grass', static fn (int $i, int $j): float => ($i + $j) * 2.0 - self::LINE, 'diag');
    }

    /** @return list<float> x + z of every vertex */
    private static function sums(MeshData $m): array
    {
        $out = [];
        for ($i = 0; $i < intdiv(count($m->vertices), 3); $i++) {
            $out[] = $m->vertices[$i * 3] + $m->vertices[$i * 3 + 2];
        }

        return $out;
    }

    private static function area(MeshData $m): float
    {
        $a = 0.0;
        for ($i = 0; $i < count($m->indices); $i += 3) {
            [$p, $q, $r] = [$m->indices[$i], $m->indices[$i + 1], $m->indices[$i + 2]];
            $a += 0.5 * abs(($m->vertices[$q * 3] - $m->vertices[$p * 3]) * ($m->vertices[$r * 3 + 2] - $m->vertices[$p * 3 + 2])
                - ($m->vertices[$r * 3] - $m->vertices[$p * 3]) * ($m->vertices[$q * 3 + 2] - $m->vertices[$p * 3 + 2]));
        }

        return $a;
    }

    public function testWithoutABorderTheZonesFollowTriangleEdgesInSteps(): void
    {
        $meshes = HeightfieldGround::build(self::grid(), [], self::zone());
        // A grass triangle reaches over the true line (its corner is on the sand side): the staircase.
        self::assertGreaterThan(self::LINE + 0.1, max(self::sums($meshes['grass'])));
    }

    public function testWithABorderTheCutIsTheExactLineAndTheZonesShareItWithoutGaps(): void
    {
        $meshes = HeightfieldGround::build(self::grid(), [], self::zone(), 1.0, 0.0, 0, 1.0e-6, self::border());
        self::assertSame(['grass', 'sand'], array_keys($meshes));
        self::assertEqualsWithDelta(self::LINE, min(self::sums($meshes['sand'])), 1e-6, 'sand starts exactly on the line');
        self::assertEqualsWithDelta(self::LINE, max(self::sums($meshes['grass'])), 1e-6, 'grass ends exactly on it');

        // Together the two zones cover the lattice's area exactly (no gap, no overlap) ...
        $plain = HeightfieldGround::build(self::grid(), [], static fn (float $x, float $z): string => 'all');
        self::assertEqualsWithDelta(self::area($plain['all']), self::area($meshes['sand']) + self::area($meshes['grass']), 1e-6);

        // ... and the union is as closed as the plain ground: no new open edge, no T-junction, no non-manifold edge.
        $union = MeshData::merge($meshes['sand'], $meshes['grass']);
        $reference = MeshCleanup::topology($plain['all'], 1e-6);
        $topology = MeshCleanup::topology($union, 1e-6);
        // The line meets the lattice's outer boundary twice and splits one boundary edge each time: two more edges there, none inside.
        self::assertSame($reference['openEdges'] + 2, $topology['openEdges']);
        self::assertSame(0, $topology['nonManifoldEdges']);
        self::assertSame(0, $topology['flippedEdges']);
    }

    public function testATriangleInAThirdZoneIsLeftAlone(): void
    {
        $zone = static fn (float $x, float $z): string => $x < 10.0 ? 'void' : ($x + $z > self::LINE ? 'sand' : 'grass');
        $meshes = HeightfieldGround::build(self::grid(), [], $zone, 1.0, 0.0, 0, 1.0e-6, self::border());
        self::assertArrayHasKey('void', $meshes);
        foreach (array_keys($meshes['void']->vertices) as $k) {
            if ($k % 3 === 0) {
                self::assertLessThanOrEqual(12.0 + 1e-9, $meshes['void']->vertices[$k], 'the void keeps its own outline');
            }
        }
    }

    public function testFlatBlocksDoNotHideTheBorder(): void
    {
        $flat = static fn (float $x, float $z): float => 1.0;
        $grid = HeightfieldGrid::sample(0.0, 0.0, 64.0, 64.0, 2.0, $flat);
        $line = 40.3;
        $border = new HeightfieldZoneBorder('sand', 'grass', static fn (int $i, int $j): float => ($i + $j) * 2.0 - $line, 'diag2');
        $zone = static fn (float $x, float $z): string => $x + $z > $line ? 'sand' : 'grass';
        $meshes = HeightfieldGround::build($grid, [], $zone, 1.0, 0.0, 4, 1.0e-6, $border);
        self::assertEqualsWithDelta($line, min(self::sums($meshes['sand'])), 1e-6);
        self::assertEqualsWithDelta(64.0 * 64.0, self::area($meshes['sand']) + self::area($meshes['grass']), 1e-6);
    }

    public function testASmoothedBorderRoundsABinaryLatticeAndAZoneFunctionIsRequired(): void
    {
        // A stair-stepped binary lattice (positive where i + j > 15 on a coarse parity pattern) gets a gentle line.
        $border = HeightfieldZoneBorder::smoothed('sand', 'grass', static fn (int $i, int $j): bool => $i + intdiv($j, 2) * 2 > 15, 2, 'stairs');
        self::assertGreaterThan(0.0, $border->valueAt(30, 0));
        self::assertLessThan(0.0, $border->valueAt(0, 0));
        self::expectException(\InvalidArgumentException::class);
        HeightfieldGround::build(self::grid(), [], null, 1.0, 0.0, 0, 1.0e-6, $border);
    }

    public function testCornersWithoutGroundDoNotDragTheSmoothedBorder(): void
    {
        // Sand below j = 0, grass from j = 0 on; everything left of i = 0 is sea.
        $sand = static fn (int $i, int $j): bool => $j < 0;
        $coast = static fn (int $i, int $j): ?bool => $i < 0 ? null : $j < 0;
        $open = HeightfieldZoneBorder::smoothed('sand', 'grass', $sand, 2);
        $island = HeightfieldZoneBorder::smoothed('sand', 'grass', $coast, 2);
        $seaAsGrass = HeightfieldZoneBorder::smoothed('sand', 'grass', static fn (int $i, int $j): bool => $coast($i, $j) === true, 2);
        for ($j = -4; $j <= 4; $j++) {
            self::assertEqualsWithDelta($open->valueAt(10, $j), $island->valueAt(0, $j), 1e-12, "at the coast as inland, row $j");
        }
        self::assertGreaterThan(0.0, $island->valueAt(0, -1));
        self::assertLessThan(0.0, $seaAsGrass->valueAt(0, -1), 'counting the sea would pull the border inland');

        // An exact tie is decided by the corner itself, never zero.
        $half = HeightfieldZoneBorder::smoothed('a', 'b', static fn (int $i, int $j): ?bool => $j === 0 && $i !== 0 ? null : ($j === 0 ? true : $j < 0), 1);
        self::assertNotSame(0.0, $half->valueAt(0, 0));
        $none = HeightfieldZoneBorder::smoothed('a', 'b', static fn (int $i, int $j): ?bool => null, 1);
        self::assertSame(-0.001, $none->valueAt(3, 3));
    }

    public function testTheBorderEntersTheContentKeyOnlyWhenUsed(): void
    {
        $g = self::grid();
        self::assertSame(HeightfieldGround::contentKey($g, [], 'z'), HeightfieldGround::contentKey($g, [], 'z', 1.0, 0.05, 0, 1.0e-6, null));
        self::assertNotSame(HeightfieldGround::contentKey($g, [], 'z'), HeightfieldGround::contentKey($g, [], 'z', 1.0, 0.05, 0, 1.0e-6, self::border()));
    }
}
