<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use InvalidArgumentException;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\ShippingContainerMesh;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShippingContainerMeshTest extends TestCase
{
    private const PARTS = ['walls', 'doors', 'frame', 'castings', 'hardware'];

    /** @return iterable<string, array{float, float, float}> */
    public static function sizes(): iterable
    {
        yield '20 ft' => [ShippingContainerMesh::LENGTH_20FT, ShippingContainerMesh::HEIGHT_STANDARD, ShippingContainerMesh::WIDTH];
        yield '40 ft high cube' => [ShippingContainerMesh::LENGTH_40FT, ShippingContainerMesh::HEIGHT_HIGH_CUBE, ShippingContainerMesh::WIDTH];
        yield 'small site box' => [3.0, 2.2, 2.0];
    }

    #[DataProvider('sizes')]
    public function testOuterSizeIsExactAndStandsOnTheGround(float $length, float $height, float $width): void
    {
        $mesh = ShippingContainerMesh::generate($length, $height, $width);

        [$min, $max] = MeshChecks::bounds($mesh);
        self::assertEqualsWithDelta([-$length / 2, 0.0, -$width / 2], $min, 1e-9);
        self::assertEqualsWithDelta([$length / 2, $height, $width / 2], $max, 1e-9);
        self::assertTrue(MeshChecks::isFiniteWithUnitNormals($mesh));
    }

    public function testPartsAreNamedAndAddUpToTheMergedMesh(): void
    {
        $parts = ShippingContainerMesh::parts();

        self::assertSame(self::PARTS, array_keys($parts));
        $sum = array_sum(array_map(static fn (MeshData $m): int => $m->triangleCount(), $parts));
        self::assertSame($sum, ShippingContainerMesh::generate()->triangleCount());
    }

    public function testTriangleBudget(): void
    {
        self::assertLessThanOrEqual(1000, ShippingContainerMesh::generate()->triangleCount());
        self::assertLessThanOrEqual(1500, ShippingContainerMesh::generate(ShippingContainerMesh::LENGTH_40FT)->triangleCount());
    }

    public function testSideWallsAreCorrugatedAndCanBeFlat(): void
    {
        $corrugated = ShippingContainerMesh::parts()['walls'];
        $flat = ShippingContainerMesh::parts(corrugationPitch: 0.0)['walls'];

        self::assertGreaterThan(200, $corrugated->triangleCount());
        // Two sides, front end, roof, floor: one quad each.
        self::assertSame(10, $flat->triangleCount());

        // The side wall reaches two depths that differ by the corrugation depth.
        $depths = [];
        $v = $corrugated->vertices;
        $n = $corrugated->normals;
        for ($i = 0; $i < count($v); $i += 3) {
            if ($n[$i + 2] > 0.999) {
                $depths[] = round($v[$i + 2], 6);
            }
        }
        self::assertEqualsWithDelta(0.036, max($depths) - min($depths), 1e-6);
    }

    public function testWallsFaceOutwards(): void
    {
        $walls = ShippingContainerMesh::parts()['walls'];
        $v = $walls->vertices;
        foreach (array_chunk($walls->indices, 3) as [$a, $b, $c]) {
            $z = ($v[$a * 3 + 2] + $v[$b * 3 + 2] + $v[$c * 3 + 2]) / 3;
            if (abs($z) > ShippingContainerMesh::WIDTH / 2 - 0.1) {
                self::assertGreaterThanOrEqual(-1e-9, $walls->normals[$a * 3 + 2] * $z, 'side wall faces inwards');
            }
        }
    }

    public function testTrianglesAreWoundAlongTheirNormals(): void
    {
        $mesh = ShippingContainerMesh::generate();
        $v = $mesh->vertices;
        foreach (array_chunk($mesh->indices, 3) as [$a, $b, $c]) {
            [$a, $b, $c] = [$a * 3, $b * 3, $c * 3];
            $u = [$v[$b] - $v[$a], $v[$b + 1] - $v[$a + 1], $v[$b + 2] - $v[$a + 2]];
            $w = [$v[$c] - $v[$a], $v[$c + 1] - $v[$a + 1], $v[$c + 2] - $v[$a + 2]];
            $dot = ($u[1] * $w[2] - $u[2] * $w[1]) * $mesh->normals[$a]
                + ($u[2] * $w[0] - $u[0] * $w[2]) * $mesh->normals[$a + 1]
                + ($u[0] * $w[1] - $u[1] * $w[0]) * $mesh->normals[$a + 2];
            self::assertGreaterThan(0.0, $dot);
        }
    }

    public function testDoorEndCarriesFourLockingBars(): void
    {
        $hardware = ShippingContainerMesh::parts()['hardware'];

        [$min] = MeshChecks::bounds($hardware);
        self::assertGreaterThan(ShippingContainerMesh::LENGTH_20FT / 2 - 0.1, $min[0], 'all hardware sits at the door end');

        // Bar front faces: the tall faces looking out of the door end.
        $bars = [];
        $v = $hardware->vertices;
        foreach (array_chunk($hardware->indices, 3) as [$a, $b, $c]) {
            $ys = [$v[$a * 3 + 1], $v[$b * 3 + 1], $v[$c * 3 + 1]];
            if ($hardware->normals[$a * 3] > 0.999 && max($ys) - min($ys) > 2.0) {
                $bars[(string) round(min($v[$a * 3 + 2], $v[$b * 3 + 2], $v[$c * 3 + 2]), 3)] = true;
            }
        }
        self::assertCount(4, $bars);
    }

    public function testSameArgumentsSameBytes(): void
    {
        self::assertEquals(ShippingContainerMesh::generate(), ShippingContainerMesh::generate());
    }

    public function testImpossibleSizesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ShippingContainerMesh::generate(length: 0.3);
    }
}
