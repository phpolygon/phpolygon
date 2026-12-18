<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use InvalidArgumentException;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\SphereZoneMesh;
use PHPUnit\Framework\TestCase;

/** A latitude band of a sphere to paint on: outward normals, outside-facing winding, readable UVs. */
final class SphereZoneMeshTest extends TestCase
{
    private const HALF_PI = M_PI / 2.0;

    public function testCountsForRowsTimesSegments(): void
    {
        $m = SphereZoneMesh::generate(2.0, -0.3, 0.4, 5, 12);
        self::assertSame(6 * 13, $m->vertexCount());
        self::assertSame(2 * 5 * 12, $m->triangleCount());
        self::assertCount($m->vertexCount() * 2, $m->uvs);
        self::assertCount($m->vertexCount() * 3, $m->normals);
    }

    public function testNormalsPointOutwardAndAreUnit(): void
    {
        foreach ([[-0.5, 0.5], [0.5, -0.5], [0.2, 0.9]] as [$from, $to]) {
            $m = SphereZoneMesh::generate(3.0, $from, $to, 4, 16, 0.25);
            for ($i = 0, $c = count($m->vertices); $i < $c; $i += 3) {
                $dot = $m->vertices[$i] * $m->normals[$i]
                    + $m->vertices[$i + 1] * $m->normals[$i + 1]
                    + $m->vertices[$i + 2] * $m->normals[$i + 2];
                self::assertGreaterThan(0.0, $dot);
                self::assertEqualsWithDelta(3.25, $dot, 1e-9, 'on the offset shell, normal = position / length');
                $len = sqrt($m->normals[$i] ** 2 + $m->normals[$i + 1] ** 2 + $m->normals[$i + 2] ** 2);
                self::assertEqualsWithDelta(1.0, $len, 1e-9);
            }
        }
    }

    public function testNoBackFacingTrianglesSeenFromOutside(): void
    {
        foreach ([[-0.5, 0.5], [0.5, -0.5], [-self::HALF_PI, self::HALF_PI], [self::HALF_PI, -self::HALF_PI], [0.1, 0.12]] as [$from, $to]) {
            $m = SphereZoneMesh::generate(1.5, $from, $to, 6, 20);
            self::assertGreaterThan(0, $m->triangleCount());
            for ($t = 0, $c = count($m->indices); $t < $c; $t += 3) {
                $p = [];
                for ($k = 0; $k < 3; $k++) {
                    $o = $m->indices[$t + $k] * 3;
                    $p[] = [$m->vertices[$o], $m->vertices[$o + 1], $m->vertices[$o + 2]];
                }
                $e1 = [$p[1][0] - $p[0][0], $p[1][1] - $p[0][1], $p[1][2] - $p[0][2]];
                $e2 = [$p[2][0] - $p[0][0], $p[2][1] - $p[0][1], $p[2][2] - $p[0][2]];
                $n = [
                    $e1[1] * $e2[2] - $e1[2] * $e2[1],
                    $e1[2] * $e2[0] - $e1[0] * $e2[2],
                    $e1[0] * $e2[1] - $e1[1] * $e2[0],
                ];
                $centre = [
                    ($p[0][0] + $p[1][0] + $p[2][0]) / 3.0,
                    ($p[0][1] + $p[1][1] + $p[2][1]) / 3.0,
                    ($p[0][2] + $p[1][2] + $p[2][2]) / 3.0,
                ];
                $facing = $n[0] * $centre[0] + $n[1] * $centre[1] + $n[2] * $centre[2];
                self::assertGreaterThan(1e-12, $facing, "triangle $t faces inward or is degenerate ($from..$to)");
            }
        }
    }

    public function testUvOrientation(): void
    {
        $segments = 8;
        $rows = 4;
        $m = SphereZoneMesh::generate(1.0, -0.4, 0.6, $rows, $segments);
        $stride = $segments + 1;
        for ($i = 0; $i <= $rows; $i++) {
            for ($j = 0; $j <= $segments; $j++) {
                $v = $i * $stride + $j;
                self::assertEqualsWithDelta(1.0 - $j / $segments, $m->uvs[$v * 2], 1e-12);
                self::assertEqualsWithDelta($i / $rows, $m->uvs[$v * 2 + 1], 1e-12);
                if ($j > 0) {
                    self::assertLessThan($m->uvs[($v - 1) * 2], $m->uvs[$v * 2], 'u falls with the segment index');
                }
                if ($i > 0) {
                    self::assertGreaterThan($m->uvs[($v - $stride) * 2 + 1], $m->uvs[$v * 2 + 1], 'v rises with the row');
                }
            }
        }
        // Text reads left to right when u rises = against the segment index: seen from outside at +X
        // (looking down -X, +Y up) the right-hand side is -Z, so u rising must move towards -Z.
        $a = $m->vertices; // row 0, column 0 is on +X
        $col0z = $a[2];
        $col1z = $a[3 + 2];
        self::assertGreaterThan($col0z, $col1z, 'column 1 (smaller u) lies towards +Z, the left side seen from outside');
    }

    public function testSeamClosure(): void
    {
        $segments = 10;
        $m = SphereZoneMesh::generate(2.0, -0.5, 0.5, 3, $segments);
        $stride = $segments + 1;
        for ($i = 0; $i <= 3; $i++) {
            $first = ($i * $stride) * 3;
            $last = ($i * $stride + $segments) * 3;
            for ($k = 0; $k < 3; $k++) {
                self::assertSame($m->vertices[$first + $k], $m->vertices[$last + $k], 'seam positions are bit-identical');
                self::assertSame($m->normals[$first + $k], $m->normals[$last + $k]);
            }
            self::assertEqualsWithDelta(1.0, $m->uvs[($i * $stride) * 2], 1e-12);
            self::assertEqualsWithDelta(0.0, $m->uvs[($i * $stride + $segments) * 2], 1e-12);
        }
    }

    public function testRepeatedCallsGiveEqualResults(): void
    {
        $a = SphereZoneMesh::generate(1.25, -0.2, 0.7, 7, 19, 0.05);
        $b = SphereZoneMesh::generate(1.25, -0.2, 0.7, 7, 19, 0.05);
        self::assertEquals($a, $b);
        self::assertSame($a->vertices, $b->vertices);
        self::assertSame($a->indices, $b->indices);
    }

    public function testFullSphereZoneHasNoDegenerateTrianglesAndLessAtPoles(): void
    {
        $rows = 6;
        $segments = 12;
        $m = SphereZoneMesh::generate(1.0, -self::HALF_PI, self::HALF_PI, $rows, $segments);
        self::assertSame(2 * $rows * $segments - 2 * $segments, $m->triangleCount());
        // Pole rows sit exactly on the axis.
        self::assertEqualsWithDelta(0.0, $m->vertices[0], 1e-12);
        self::assertEqualsWithDelta(-1.0, $m->vertices[1], 1e-12);
        $last = ($rows * ($segments + 1)) * 3;
        self::assertEqualsWithDelta(1.0, $m->vertices[$last + 1], 1e-12);
        self::assertEqualsWithDelta(0.0, $m->vertices[$last], 1e-12);
    }

    public function testSinglePoleCapDropsOneTrianglePerSegment(): void
    {
        $m = SphereZoneMesh::generate(1.0, 0.8, self::HALF_PI, 3, 9);
        self::assertSame(2 * 3 * 9 - 9, $m->triangleCount());
    }

    public function testThinZone(): void
    {
        $m = SphereZoneMesh::generate(1.0, 0.0, 0.001, 1, 32);
        self::assertSame(64, $m->triangleCount());
        $lo = INF;
        $hi = -INF;
        for ($i = 1, $c = count($m->vertices); $i < $c; $i += 3) {
            $lo = min($lo, $m->vertices[$i]);
            $hi = max($hi, $m->vertices[$i]);
        }
        self::assertLessThan(0.0011, $hi - $lo);
    }

    public function testOffsetOnlyMovesPositions(): void
    {
        $flat = SphereZoneMesh::generate(2.0, -0.3, 0.3, 2, 8);
        $lifted = SphereZoneMesh::generate(2.0, -0.3, 0.3, 2, 8, 0.5);
        self::assertSame($flat->normals, $lifted->normals);
        self::assertSame($flat->uvs, $lifted->uvs);
        self::assertSame($flat->indices, $lifted->indices);
        for ($i = 0, $c = count($flat->vertices); $i < $c; $i++) {
            self::assertEqualsWithDelta($flat->vertices[$i] * 2.5 / 2.0, $lifted->vertices[$i], 1e-9);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidArguments')]
    public function testRejectsInvalidArguments(float $radius, float $from, float $to, int $rows, int $segments, float $offset): void
    {
        $this->expectException(InvalidArgumentException::class);
        SphereZoneMesh::generate($radius, $from, $to, $rows, $segments, $offset);
    }

    /** @return array<string, array{float, float, float, int, int, float}> */
    public static function invalidArguments(): array
    {
        return [
            'zero radius'   => [0.0, -0.1, 0.1, 2, 8, 0.0],
            'collapsed'     => [1.0, 0.1, 0.1, 2, 8, 0.0],
            'no rows'       => [1.0, -0.1, 0.1, 0, 8, 0.0],
            'two segments'  => [1.0, -0.1, 0.1, 2, 2, 0.0],
            'beyond pole'   => [1.0, -0.1, 1.7, 2, 8, 0.0],
            'inside offset' => [1.0, -0.1, 0.1, 2, 8, -1.0],
        ];
    }

    public function testReturnsMeshData(): void
    {
        self::assertInstanceOf(MeshData::class, SphereZoneMesh::generate(1.0, -0.1, 0.1, 1, 3));
    }
}
