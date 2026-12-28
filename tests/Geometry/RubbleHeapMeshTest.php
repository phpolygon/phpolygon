<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use InvalidArgumentException;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\RubbleHeapMesh;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RubbleHeapMeshTest extends TestCase
{
    /** @return iterable<string, array{float, float, int}> */
    public static function heaps(): iterable
    {
        yield 'default' => [3.0, 1.5, 0];
        yield 'flat and wide' => [8.0, 0.6, 7];
        yield 'steep' => [1.0, 2.0, 12345];
    }

    #[DataProvider('heaps')]
    public function testStaysInsideRadiusAndHeight(float $radius, float $height, int $seed): void
    {
        $mesh = RubbleHeapMesh::generate($radius, $height, $seed);

        $v = $mesh->vertices;
        for ($i = 0; $i < count($v); $i += 3) {
            self::assertLessThanOrEqual($radius + 1e-9, hypot($v[$i], $v[$i + 2]));
        }
        [$min, $max] = MeshChecks::bounds($mesh);
        self::assertLessThanOrEqual($height + 1e-9, $max[1]);
        self::assertGreaterThanOrEqual(0.7 * $height, $max[1], 'the heap reaches its height');
        // Pieces may sink into the ground, but only a little.
        self::assertGreaterThanOrEqual(-0.25 * min($radius, $height), $min[1]);
        self::assertTrue(MeshChecks::isFiniteWithUnitNormals($mesh));
    }

    public function testSameSeedSameHeapOtherSeedOtherHeap(): void
    {
        self::assertEquals(RubbleHeapMesh::generate(3.0, 1.5, 42), RubbleHeapMesh::generate(3.0, 1.5, 42));
        self::assertNotEquals(
            RubbleHeapMesh::generate(3.0, 1.5, 42)->vertices,
            RubbleHeapMesh::generate(3.0, 1.5, 43)->vertices,
        );
    }

    public function testPartsAreNamedAndAddUpToTheMergedMesh(): void
    {
        $parts = RubbleHeapMesh::parts(3.0, 1.5, 3);

        self::assertSame(['mound', 'blocks', 'slabs', 'beams'], array_keys($parts));
        $sum = array_sum(array_map(static fn (MeshData $m): int => $m->triangleCount(), $parts));
        self::assertSame($sum, RubbleHeapMesh::generate(3.0, 1.5, 3)->triangleCount());
    }

    public function testTriangleBudget(): void
    {
        self::assertLessThanOrEqual(700, RubbleHeapMesh::generate(3.0, 1.5)->triangleCount());
    }

    public function testPiecesAreClosedSolidsWoundOutwards(): void
    {
        $parts = RubbleHeapMesh::parts(3.0, 1.5, 9);
        foreach (['blocks', 'slabs', 'beams'] as $name) {
            self::assertSame(0, MeshChecks::unmatchedEdges($parts[$name]), $name);
            self::assertGreaterThan(0.0, MeshChecks::signedVolume($parts[$name]), $name);
        }
    }

    /** No piece hovers: every one reaches down to the mound (or the ground) under its footprint. */
    public function testEveryPieceRestsOnTheMound(): void
    {
        foreach (range(0, 24) as $seed) {
            foreach ([[3.0, 1.5], [6.0, 1.0]] as [$radius, $height]) {
                $parts = RubbleHeapMesh::parts($radius, $height, $seed);
                // Box pieces are 6 faces of 2 triangles, each triangle with its own 3 vertices.
                foreach (['blocks', 'beams'] as $name) {
                    foreach (array_chunk($parts[$name]->vertices, 36 * 3) as $n => $piece) {
                        $gap = INF;
                        foreach (array_chunk($piece, 3) as [$x, $y, $z]) {
                            $gap = min($gap, $y - self::heightAt($parts['mound'], $x, $z));
                        }
                        self::assertLessThanOrEqual(0.02, $gap, "$name $n of seed $seed, $radius x $height, hovers");
                    }
                }
            }
        }
    }

    private static function heightAt(MeshData $mound, float $x, float $z): float
    {
        $v = $mound->vertices;
        foreach (array_chunk($mound->indices, 3) as [$a, $b, $c]) {
            [$a, $b, $c] = [$a * 3, $b * 3, $c * 3];
            $det = ($v[$b + 2] - $v[$c + 2]) * ($v[$a] - $v[$c]) + ($v[$c] - $v[$b]) * ($v[$a + 2] - $v[$c + 2]);
            $u = (($v[$b + 2] - $v[$c + 2]) * ($x - $v[$c]) + ($v[$c] - $v[$b]) * ($z - $v[$c + 2])) / $det;
            $w = (($v[$c + 2] - $v[$a + 2]) * ($x - $v[$c]) + ($v[$a] - $v[$c]) * ($z - $v[$c + 2])) / $det;
            if ($u >= -1e-9 && $w >= -1e-9 && $u + $w <= 1.0 + 1e-9) {
                return $u * $v[$a + 1] + $w * $v[$b + 1] + (1.0 - $u - $w) * $v[$c + 1];
            }
        }

        return 0.0;
    }

    public function testMoundFacesUp(): void
    {
        $mound = RubbleHeapMesh::parts(3.0, 1.5, 5)['mound'];
        for ($i = 1; $i < count($mound->normals); $i += 3) {
            self::assertGreaterThan(0.0, $mound->normals[$i]);
        }
    }

    public function testCountsAreParametersAndStreamsAreIndependent(): void
    {
        $all = RubbleHeapMesh::parts(3.0, 1.5, 11);
        $bare = RubbleHeapMesh::parts(3.0, 1.5, 11, blocks: 0, beams: 0);

        self::assertSame(0, $bare['blocks']->triangleCount());
        self::assertSame(0, $bare['beams']->triangleCount());
        self::assertEquals($all['slabs'], $bare['slabs'], 'fewer blocks must not move the slabs');
        self::assertEquals($all['mound'], $bare['mound']);
    }

    public function testNonPositiveSizeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RubbleHeapMesh::generate(0.0, 1.0);
    }
}
