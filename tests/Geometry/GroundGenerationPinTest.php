<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use PHPolygon\Geometry\ConformingRegionMesh;
use PHPolygon\Geometry\HeightfieldGrid;
use PHPolygon\Geometry\RegionShape;
use PHPUnit\Framework\TestCase;

/**
 * Pins the exact output of the ground generators that were made faster (masked lattice fill, region clipping): the hashes
 * were taken from the implementation before the change, so a faster version has to produce the very same bytes.
 */
final class GroundGenerationPinTest extends TestCase
{
    private static function terrain(float $x, float $z): float
    {
        return 0.5 * $x + 0.25 * $z + sin($x * 0.3) * cos($z * 0.2);
    }

    private static function land(float $x, float $z): ?float
    {
        return ($x > 30.0 || ($x >= 8.0 && $x <= 12.0 && $z >= 8.0 && $z <= 14.0) || hypot($x + 10.0, $z - 20.0) < 7.0) ? null : self::terrain($x, $z);
    }

    public function testMaskedLatticesAreByteIdentical(): void
    {
        $void = static fn (float $x, float $z): ?float => $x < 3.0 ? null : self::terrain($x, $z);
        self::assertSame('16c13ed1b173bc6fd7e2149693919825', HeightfieldGrid::sample(-20.0, -20.0, 40.0, 40.0, 2.0, self::terrain(...))->contentHash());
        self::assertSame('2be31b882fd41cb51ea76f5967d2c896', HeightfieldGrid::sample(-20.0, -20.0, 40.0, 40.0, 2.0, self::land(...))->contentHash());
        self::assertSame('139f9187e16e173f423526613cbfa1ff', HeightfieldGrid::sample(-20.0, -20.0, 40.0, 40.0, 2.5, self::land(...), true)->contentHash());
        self::assertSame('310ce6ff8f71c255401f0c4899a587e6', HeightfieldGrid::sample(24.0, -4.0, 44.0, 16.0, 1.0, self::land(...))->contentHash());
        self::assertSame('dcb38e3f0822f25e4372a7f93fbf3a9f', HeightfieldGrid::sample(0.0, 0.0, 6.0, 6.0, 1.0, $void)->contentHash());
    }

    public function testRegionMeshesWithSplitsAreByteIdentical(): void
    {
        $h = static fn (float $x, float $z, array $v): float => 0.1 * $x - 0.05 * $z;
        $g = ConformingRegionMesh::covering(-6.0, -6.0, 6.0, 6.0, 0.5, 1.0);
        $g->stampShape('a', RegionShape::circle(-1.0, 0.0, 3.0), 1.0);
        $g->stampShape('b', RegionShape::circle(2.0, 0.3, 3.0), 1.0);
        $g->stampShape('p', RegionShape::polyline([[-6.0, -4.0], [6.0, 3.0]], 0.8), 1.0);
        $g->derive('u', ['a', 'b'], static fn (array $v): float => min($v['a'], $v['b']));
        $g->derive('n', ['a', 'b'], static fn (array $v): float => $v['a'] - $v['b']);
        $splits = ['u', 'a', 'n', 'p'];
        $meshes = [
            $g->mesh([['u', 1], ['a', 1]], $h, [], 1.0, $splits),
            $g->mesh([['u', 1], ['a', -1]], $h, [], 1.0, $splits),
            $g->mesh([['u', -1], ['n', 1]], $h, [], 1.0, $splits),
            $g->mesh([['u', -1], ['n', -1]], $h, [], 1.0, $splits),
            $g->mesh([['p', 1]], $h, ['u'], 0.5, ['u']),
            $g->mesh([['p', -1], ['u', 1]], $h),
        ];
        $expected = [
            '131224302bce5bd62c583e3ea1324174',
            '7d015af1966db0c05c569078fb3ee0cf',
            '18977b9223882e60a55023f10f1eb89d',
            '0edac75b81aeaac3ae2323633ed600e4',
            '09f7d8ea050f5bc2ea8518587f953665',
            'e7391753fbc9ec32d1c963af31ec1d26',
        ];
        foreach ($meshes as $i => $m) {
            self::assertSame($expected[$i], hash('xxh128', serialize([$m->vertices, $m->normals, $m->uvs, $m->indices])), "region mesh {$i}");
        }
    }
}
