<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Physics;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Vec3;
use PHPolygon\Physics\CellColliderGrid;

class CellColliderGridTrianglesTest extends TestCase
{
    /**
     * Triangles with float32-exact coordinates (multiples of 1/8).
     *
     * @return list<array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float, 7: float, 8: float}>
     */
    private static function randomTriangles(int $seed, int $n, float $ox, float $oz, float $span): array
    {
        mt_srand($seed);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $x = $ox + mt_rand(0, (int) ($span * 8)) / 8;
            $z = $oz + mt_rand(0, (int) ($span * 8)) / 8;
            $y = mt_rand(0, 80) / 8;
            $s = mt_rand(1, 160) / 8;
            $out[] = [$x, $y, $z, $x + $s, $y + mt_rand(0, 40) / 8, $z, $x, $y + mt_rand(0, 40) / 8, $z + $s];
        }

        return $out;
    }

    /**
     * @param list<array<int, float>> $tris
     * @return list<string>
     */
    private static function brute(array $tris, float $x0, float $y0, float $z0, float $x1, float $y1, float $z1): array
    {
        $out = [];
        foreach ($tris as $t) {
            if (min($t[0], $t[3], $t[6]) < $x1 && max($t[0], $t[3], $t[6]) > $x0
                && min($t[1], $t[4], $t[7]) < $y1 && max($t[1], $t[4], $t[7]) > $y0
                && min($t[2], $t[5], $t[8]) < $z1 && max($t[2], $t[5], $t[8]) > $z0
            ) {
                $out[] = implode(',', $t);
            }
        }
        sort($out);

        return $out;
    }

    /**
     * @param list<array<int, float>> $tris
     * @return list<string>
     */
    private static function keys(array $tris): array
    {
        $out = array_map(static fn (array $t): string => implode(',', $t), $tris);
        sort($out);

        return $out;
    }

    public function testQueryTrianglesMatchesBruteForceAcrossCells(): void
    {
        $grid = new CellColliderGrid(8.0);
        $all = [];
        foreach ([[0, 0.0, 0.0], [1, 100.0, 0.0], [2, 0.0, 100.0]] as [$k, $ox, $oz]) {
            $tris = self::randomTriangles(40 + $k, 300, $ox, $oz, 80.0);
            $grid->addTriangles("c{$k}", CellColliderGrid::packTriangles($tris));
            $all = [...$all, ...$tris];
        }
        $grid->setActive(['c0', 'c1', 'c2']);

        mt_srand(7);
        for ($q = 0; $q < 60; $q++) {
            $x = mt_rand(-10, 190);
            $z = mt_rand(-10, 190);
            $y = mt_rand(-2, 12);
            $w = mt_rand(1, 40);
            $h = mt_rand(1, 8);
            $got = $grid->queryTriangles($x, $y, $z, $x + $w, $y + $h, $z + $w);
            $this->assertSame(self::brute($all, $x, $y, $z, $x + $w, $y + $h, $z + $w), self::keys($got), "query {$q}");
        }
        $got = $grid->queryTriangles(10.0, -1.0, 10.0, 60.0, 20.0, 60.0);
        $this->assertNotSame([], $got);
        $this->assertSame(self::brute($all, 10.0, -1.0, 10.0, 60.0, 20.0, 60.0), self::keys($got));
    }

    public function testOnlyActiveCellsAreQueried(): void
    {
        $grid = new CellColliderGrid();
        $grid->addTriangles('a', CellColliderGrid::packTriangles([[0, 0, 0, 4, 0, 0, 0, 0, 4]]));
        $grid->addTriangles('b', CellColliderGrid::packTriangles([[100, 0, 0, 104, 0, 0, 100, 0, 4]]));
        $grid->setActive(['a']);

        $this->assertCount(1, $grid->queryTriangles(-1, -1, -1, 200, 1, 10));
        $this->assertSame(1, $grid->activeTriangleCount());
        $this->assertSame(2, $grid->triangleCount());
        $grid->setActive(['a', 'b']);
        $this->assertCount(2, $grid->queryTriangles(-1, -1, -1, 200, 1, 10));
        $grid->setActive([]);
        $this->assertSame([], $grid->queryTriangles(-1, -1, -1, 200, 1, 10));
    }

    public function testBoxesAndTrianglesShareACellAndItsLifetime(): void
    {
        $grid = new CellColliderGrid();
        $grid->add('c', CellColliderGrid::packBoxes([[7, 0.0, 0.0, 0.0, 1.0, 1.0, 1.0]]));
        $grid->addTriangles('c', CellColliderGrid::packTriangles([[0, 0, 0, 4, 0, 0, 0, 0, 4]]));
        $grid->setActive(['c']);

        $this->assertSame(1, $grid->cellCount());
        $this->assertTrue($grid->isActive('c'));
        $this->assertSame([7], $grid->query(-1, -1, -1, 2, 2, 2));
        $this->assertCount(1, $grid->queryTriangles(-1, -1, -1, 2, 2, 2));

        // Replacing the triangles leaves the boxes.
        $grid->addTriangles('c', CellColliderGrid::packTriangles([]));
        $this->assertSame([7], $grid->query(-1, -1, -1, 2, 2, 2));
        $this->assertSame([], $grid->queryTriangles(-1, -1, -1, 2, 2, 2));

        $grid->addTriangles('c', CellColliderGrid::packTriangles([[0, 0, 0, 4, 0, 0, 0, 0, 4]]));
        $this->assertTrue($grid->remove('c'));
        $this->assertSame([], $grid->query(-1, -1, -1, 2, 2, 2));
        $this->assertSame([], $grid->queryTriangles(-1, -1, -1, 2, 2, 2));
        $this->assertFalse($grid->has('c'));
        $this->assertFalse($grid->remove('c'));
    }

    public function testATriangleOnlyCellCountsAsACell(): void
    {
        $grid = new CellColliderGrid();
        $grid->addTriangles('t', CellColliderGrid::packTriangles([[0, 0, 0, 4, 0, 0, 0, 0, 4]]));
        $grid->setActive(['t']);

        $this->assertTrue($grid->has('t'));
        $this->assertTrue($grid->isActive('t'));
        $this->assertSame(1, $grid->activeCellCount());
    }

    public function testQueryBoxesReturnsTheBoxesThemselves(): void
    {
        $grid = new CellColliderGrid();
        $grid->add('c', CellColliderGrid::packBoxes([[5, 1.0, 2.0, 3.0, 4.0, 5.0, 6.0], [9, 50.0, 0.0, 0.0, 51.0, 1.0, 1.0]]));
        $grid->setActive(['c']);

        $this->assertSame([[5, 1.0, 2.0, 3.0, 4.0, 5.0, 6.0]], $grid->queryBoxes(0, 0, 0, 10, 10, 10));
        $this->assertSame([5], $grid->query(0, 0, 0, 10, 10, 10));
    }

    public function testTriangleHeightOnASlope(): void
    {
        // 0..10 m in x rising to 5 m: height = x / 2.
        $grid = new CellColliderGrid();
        $grid->addTriangles('s', CellColliderGrid::packTriangles([
            [0, 0, 0, 0, 0, 10, 10, 5, 0],
            [0, 0, 10, 10, 5, 10, 10, 5, 0],
        ]));
        $grid->setActive(['s']);

        $this->assertEqualsWithDelta(2.0, $grid->triangleHeight(4.0, 3.0, 100.0), 1e-5);
        $this->assertEqualsWithDelta(5.0, $grid->triangleHeight(10.0, 10.0, 100.0), 1e-5);
        $this->assertNull($grid->triangleHeight(11.0, 3.0, 100.0), 'outside');
        $this->assertNull($grid->triangleHeight(4.0, 3.0, 1.0), 'the surface lies above maxY');
    }

    public function testTriangleHeightPicksTheHighestSurfaceAtOrBelowMaxY(): void
    {
        $grid = new CellColliderGrid();
        $grid->addTriangles('s', CellColliderGrid::packTriangles([
            [0, 0, 0, 0, 0, 10, 10, 0, 0],     // floor at 0
            [0, 4, 0, 0, 4, 10, 10, 4, 0],     // slab at 4
        ]));
        $grid->setActive(['s']);

        $this->assertEqualsWithDelta(4.0, $grid->triangleHeight(2.0, 2.0, 5.0), 1e-5);
        $this->assertEqualsWithDelta(0.0, $grid->triangleHeight(2.0, 2.0, 3.0), 1e-5);
    }

    public function testRaycastFindsTheNearestBoxOrTriangle(): void
    {
        $grid = new CellColliderGrid();
        $grid->add('c', CellColliderGrid::packBoxes([[3, 5.0, 0.0, -1.0, 6.0, 2.0, 1.0]]));
        $grid->addTriangles('c', CellColliderGrid::packTriangles([[10, -5, -5, 10, 5, -5, 10, 0, 5]]));   // a wall at x = 10
        $grid->setActive(['c']);

        $hit = $grid->raycast(0.0, 1.0, 0.0, 1.0, 0.0, 0.0, 100.0);
        $this->assertNotNull($hit);
        $this->assertSame('box', $hit['kind']);
        $this->assertSame(3, $hit['id']);
        $this->assertEqualsWithDelta(5.0, $hit['distance'], 1e-9);

        // Over the box: the wall.
        $hit = $grid->raycast(0.0, 2.2, 0.0, 1.0, 0.0, 0.0, 100.0);
        $this->assertNotNull($hit);
        $this->assertSame('triangle', $hit['kind']);
        $this->assertEqualsWithDelta(10.0, $hit['distance'], 1e-9);

        // Clipped, away, and a direction that is not normalised.
        $this->assertNull($grid->raycast(0.0, 2.2, 0.0, 1.0, 0.0, 0.0, 9.0));
        $this->assertNull($grid->raycast(0.0, 2.2, 0.0, -1.0, 0.0, 0.0, 100.0));
        $hit = $grid->raycast(0.0, 1.0, 0.0, 4.0, 0.0, 0.0, 100.0);
        $this->assertNotNull($hit);
        $this->assertEqualsWithDelta(5.0, $hit['distance'], 1e-9);
        $this->assertNull($grid->raycast(0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 100.0), 'no direction');
    }

    public function testRaycastIgnoresInactiveCells(): void
    {
        $grid = new CellColliderGrid();
        $grid->add('c', CellColliderGrid::packBoxes([[3, 5.0, 0.0, -1.0, 6.0, 2.0, 1.0]]));
        $this->assertNull($grid->raycast(0.0, 1.0, 0.0, 1.0, 0.0, 0.0, 100.0));
        $grid->setActive(['c']);
        $this->assertNotNull($grid->raycast(0.0, 1.0, 0.0, 1.0, 0.0, 0.0, 100.0));
    }

    public function testSweepCapsuleReturnsWhatTheSweptVolumeTouches(): void
    {
        $grid = new CellColliderGrid();
        $grid->add('c', CellColliderGrid::packBoxes([[1, 4.0, 0.0, -1.0, 5.0, 3.0, 1.0], [2, 40.0, 0.0, 0.0, 41.0, 3.0, 1.0]]));
        $grid->addTriangles('c', CellColliderGrid::packTriangles([[6, 0, -2, 6, 0, 2, 8, 0, 0], [60, 0, 0, 60, 0, 2, 62, 0, 0]]));
        $grid->setActive(['c']);

        $sweep = $grid->sweepCapsule(new Vec3(0.0, 0.0, 0.0), new Vec3(7.0, 0.0, 0.0), 0.3, 1.8);

        $this->assertSame([1], array_column($sweep['boxes'], 0));
        $this->assertCount(1, $sweep['triangles']);
        $this->assertSame(6.0, $sweep['triangles'][0][0]);

        $none = $grid->sweepCapsule(new Vec3(0.0, 10.0, 0.0), new Vec3(7.0, 10.0, 0.0), 0.3, 1.8);
        $this->assertSame([], $none['boxes']);
        $this->assertSame([], $none['triangles']);
    }

    public function testRevisionChangesWithEveryEditAndActivationChange(): void
    {
        $grid = new CellColliderGrid();
        $r0 = $grid->revision();
        $grid->add('c', CellColliderGrid::packBoxes([]));
        $r1 = $grid->revision();
        $grid->addTriangles('c', CellColliderGrid::packTriangles([]));
        $r2 = $grid->revision();
        $grid->setActive(['c']);
        $r3 = $grid->revision();
        $grid->setActive(['c']);
        $r4 = $grid->revision();
        $grid->remove('c');
        $r5 = $grid->revision();
        $grid->remove('c');

        $this->assertSame(5, count(array_unique([$r0, $r1, $r2, $r3, $r5])));
        $this->assertSame($r3, $r4, 'an unchanged active set is no change');
        $this->assertSame($r5, $grid->revision(), 'removing nothing is no change');
    }

    public function testMalformedTrianglesAreRejected(): void
    {
        $grid = new CellColliderGrid();
        try {
            $grid->addTriangles('c', str_repeat("\0", 35));
            $this->fail('35 bytes accepted');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(\InvalidArgumentException::class);
        CellColliderGrid::packTriangles([[1, 2, 3]]);
    }

    public function testPackedFormatIsThirtySixBytesPerTriangle(): void
    {
        $this->assertSame(72, strlen(CellColliderGrid::packTriangles([[0, 0, 0, 1, 0, 0, 0, 0, 1], [0, 1, 0, 1, 1, 0, 0, 1, 1]])));
        $this->assertSame('', CellColliderGrid::packTriangles([]));
    }

    public function testPrepareBuildsTriangleIndexesToo(): void
    {
        $grid = new CellColliderGrid();
        $grid->addTriangles('c', CellColliderGrid::packTriangles(self::randomTriangles(3, 500, 0.0, 0.0, 60.0)));
        $grid->prepare('c');
        $grid->setActive(['c']);

        $this->assertNotSame([], $grid->queryTriangles(0, -1, 0, 70, 20, 70));
    }
}
