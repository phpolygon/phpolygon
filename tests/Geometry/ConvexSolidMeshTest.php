<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\ConvexSolidMesh;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Math\Vec3;

final class ConvexSolidMeshTest extends TestCase
{
    /** @return array{list<Vec3>, list<Vec3>} a sloped roof slab */
    private static function slab(): array
    {
        $top = [new Vec3(0.0, 1.0, 0.0), new Vec3(3.0, 2.0, 0.0), new Vec3(3.0, 2.0, 4.0), new Vec3(0.0, 1.0, 4.0)];

        return [$top, array_map(static fn (Vec3 $p): Vec3 => new Vec3($p->x, $p->y - 0.5, $p->z), $top)];
    }

    /** Every triangle winds towards its stored normal, and the normal points away from the centre. */
    private static function assertOutward(MeshData $mesh, Vec3 $inside): void
    {
        $at = static fn (array $a, int $i): Vec3 => new Vec3($a[$i * 3], $a[$i * 3 + 1], $a[$i * 3 + 2]);
        for ($t = 0; $t < count($mesh->indices); $t += 3) {
            [$i, $j, $k] = [$mesh->indices[$t], $mesh->indices[$t + 1], $mesh->indices[$t + 2]];
            $a = $at($mesh->vertices, $i);
            $cross = $at($mesh->vertices, $j)->sub($a)->cross($at($mesh->vertices, $k)->sub($a));
            $normal = $at($mesh->normals, $i);
            self::assertGreaterThanOrEqual(0.0, $cross->dot($normal));
            self::assertGreaterThan(0.0, $normal->dot($a->sub($inside)));
            self::assertEqualsWithDelta(1.0, $normal->length(), 1e-9);
        }
    }

    public function testAQuadPrismHasSixFacesWithOwnVertices(): void
    {
        [$top, $bottom] = self::slab();
        $mesh = ConvexSolidMesh::prism($top, $bottom);

        self::assertSame(24, $mesh->vertexCount());
        self::assertSame(12, $mesh->triangleCount());
        self::assertSame(array_fill(0, 48, 0.0), $mesh->uvs);
        self::assertOutward($mesh, new Vec3(1.5, 1.25, 2.0));
    }

    public function testTheListingDirectionOfTheOutlinesDoesNotMatter(): void
    {
        [$top, $bottom] = self::slab();
        $mesh = ConvexSolidMesh::prism(array_reverse($top), array_reverse($bottom));

        self::assertSame(12, $mesh->triangleCount());
        self::assertOutward($mesh, new Vec3(1.5, 1.25, 2.0));
    }

    public function testTrianglePrism(): void
    {
        $top = [new Vec3(0.0, 1.0, 0.0), new Vec3(2.0, 1.0, 0.0), new Vec3(0.0, 1.0, 2.0)];
        $bottom = array_map(static fn (Vec3 $p): Vec3 => new Vec3($p->x, 0.0, $p->z), $top);
        $mesh = ConvexSolidMesh::prism($top, $bottom);

        self::assertSame(3 + 3 + 3 * 4, $mesh->vertexCount());
        self::assertSame(1 + 1 + 3 * 2, $mesh->triangleCount());
        self::assertOutward($mesh, new Vec3(0.6, 0.5, 0.6));
    }

    public function testFacesWithoutAreaAreLeftOut(): void
    {
        // A wall whose top meets the base at one end: that side face has no area.
        $top = [new Vec3(0.0, 0.0, 0.0), new Vec3(2.0, 1.0, 0.0), new Vec3(2.0, 1.0, 0.2), new Vec3(0.0, 0.0, 0.2)];
        $bottom = array_map(static fn (Vec3 $p): Vec3 => new Vec3($p->x, 0.0, $p->z), $top);
        $mesh = ConvexSolidMesh::prism($top, $bottom);

        self::assertSame(5 * 4, $mesh->vertexCount());
        foreach ($mesh->normals as $component) {
            self::assertTrue(is_finite($component));
        }
    }

    public function testOutlinesMustMatch(): void
    {
        [$top, $bottom] = self::slab();
        $this->expectException(InvalidArgumentException::class);
        ConvexSolidMesh::prism($top, array_slice($bottom, 0, 3));
    }
}
