<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use PHPolygon\Geometry\ConformingRegionMesh;
use PHPolygon\Geometry\HeightfieldGrid;
use PHPolygon\Geometry\RegionShape;
use PHPUnit\Framework\TestCase;

/**
 * Pins the exact output of the ground generators that were made faster (masked lattice fill, region clipping): the hashes
 * were taken from the implementation before the change, so a faster version has to produce the very same bytes. The inputs avoid libm calls (sin, cos, hypot), and the region meshes
 * are rounded to 9 decimals, because trig inside the region shapes differs in the last bits between platforms.
 */
final class GroundGenerationPinTest extends TestCase
{
    private static function terrain(float $x, float $z): float
    {
        return 0.5 * $x + 0.25 * $z + ($x * $x * 0.01 - $z * $x * 0.02 + $z * $z * 0.005);
    }

    private static function land(float $x, float $z): ?float
    {
        return ($x > 30.0 || ($x >= 8.0 && $x <= 12.0 && $z >= 8.0 && $z <= 14.0) || sqrt(($x + 10.0) * ($x + 10.0) + ($z - 20.0) * ($z - 20.0)) < 7.0) ? null : self::terrain($x, $z);
    }

    /**
     * @param array<int, mixed> $values
     * @return array<int, mixed>
     */
    private static function rounded(array $values): array
    {
        return array_map(static fn ($v) => is_float($v) ? round($v, 9) : $v, $values);
    }

    public function testMaskedLatticesAreByteIdentical(): void
    {
        $void = static fn (float $x, float $z): ?float => $x < 3.0 ? null : self::terrain($x, $z);
        self::assertSame('bf3481418cb0ab0e4e974ca99ab0c885', HeightfieldGrid::sample(-20.0, -20.0, 40.0, 40.0, 2.0, self::terrain(...))->contentHash());
        self::assertSame('27248a4042919e3a688870fe38a2d6a2', HeightfieldGrid::sample(-20.0, -20.0, 40.0, 40.0, 2.0, self::land(...))->contentHash());
        self::assertSame('be72ff4a3fdce47999f46a628951b9a6', HeightfieldGrid::sample(-20.0, -20.0, 40.0, 40.0, 2.5, self::land(...), true)->contentHash());
        self::assertSame('33b0df2f7ada5a785ba717259e199549', HeightfieldGrid::sample(24.0, -4.0, 44.0, 16.0, 1.0, self::land(...))->contentHash());
        self::assertSame('7755dc8177f1b05d7ffc9db5f64dbd79', HeightfieldGrid::sample(0.0, 0.0, 6.0, 6.0, 1.0, $void)->contentHash());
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
            'f52a226391c8471d22ae6fec31417e56',
            'daa915e9e01a3ee47337d573707dc35f',
            '11c72ba48a632adf04c851fa3832b014',
            '4924f83c5145049413689b865477693d',
            'fe6d801846163633710b7d8d72660e55',
            'e118880c1ca6c7c64736f29950c48684',
        ];
        foreach ($meshes as $i => $m) {
            self::assertSame($expected[$i], hash('xxh128', serialize([self::rounded($m->vertices), self::rounded($m->normals), self::rounded($m->uvs), $m->indices])), "region mesh {$i}");
        }
    }
}
