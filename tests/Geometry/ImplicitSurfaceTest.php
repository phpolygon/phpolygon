<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use PHPolygon\Geometry\Implicit\DistanceGrid;
use PHPolygon\Geometry\Implicit\SurfaceNets;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshDecimator;
use PHPolygon\Geometry\TubeLoftMesh;
use PHPolygon\Geometry\TubeStation;
use PHPolygon\Math\Vec3;
use PHPUnit\Framework\TestCase;

/** DistanceGrid, SurfaceNets, MeshDecimator, TubeLoftMesh and MeshData::withSmoothNormals(). */
final class ImplicitSurfaceTest extends TestCase
{
    /** @return list<TubeStation> a rod of radius 0.1 along Y */
    private static function rod(float $x = 0.0): array
    {
        return [
            TubeStation::ellipse(new Vec3($x, -0.2, 0.0), 0.1, 0.1),
            TubeStation::ellipse(new Vec3($x, 0.2, 0.0), 0.1, 0.1),
        ];
    }

    private static function grid(): DistanceGrid
    {
        return new DistanceGrid(new Vec3(-0.4, -0.4, -0.2), new Vec3(0.4, 0.4, 0.2), 0.02);
    }

    private static function surface(DistanceGrid $grid): MeshData
    {
        return SurfaceNets::generate($grid);
    }

    public function testExtractsAClosedSurfaceOnTheField(): void
    {
        $grid = self::grid();
        $grid->addTube(self::rod(), new Vec3(0.0, 0.0, 1.0));
        $mesh = self::surface($grid);

        self::assertSame(0, MeshChecks::unmatchedEdges($mesh));
        self::assertLessThan(0.0, MeshChecks::signedVolume($mesh));
        self::assertTrue(MeshChecks::isFiniteWithUnitNormals($mesh));
        [$min, $max] = MeshChecks::bounds($mesh);
        self::assertEqualsWithDelta(0.1, $max[0], 0.01);
        self::assertEqualsWithDelta(-0.3, $min[1], 0.012, 'rounded end one radius past the station');
    }

    public function testSmoothUnionFillsTheCreaseThatAHardUnionKeeps(): void
    {
        $volume = static function (float $radius): float {
            $a = self::grid();
            $a->addTube(self::rod(-0.08), new Vec3(0.0, 0.0, 1.0));
            $b = $a->blank();
            $b->addTube(self::rod(0.08), new Vec3(0.0, 0.0, 1.0));
            $a->smoothUnion($b, $radius);

            return -MeshChecks::signedVolume(self::surface($a));
        };

        self::assertGreaterThan($volume(0.0) * 1.01, $volume(0.08));
    }

    public function testDecimationKeepsShapeAndTopology(): void
    {
        $grid = self::grid();
        $grid->addTube(self::rod(), new Vec3(0.0, 0.0, 1.0));
        $dense = self::surface($grid);
        $small = MeshDecimator::decimate($dense, 300);

        self::assertLessThanOrEqual(300, $small->triangleCount());
        self::assertSame(0, MeshChecks::unmatchedEdges($small));
        self::assertEqualsWithDelta(MeshChecks::signedVolume($dense), MeshChecks::signedVolume($small), 0.001);
        self::assertEquals($small, MeshDecimator::decimate($dense, 300), 'deterministic');
        self::assertSame($small, MeshDecimator::decimate($small, 5000), 'already within the budget');
    }

    public function testRejectsUnusableInput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::grid()->addTube(self::rod(), new Vec3(0.0, 1.0, 0.0));
    }

    public function testTubeLoftIsClosedAndSmoothNormalsAgreeWithItsOwn(): void
    {
        $tube = TubeLoftMesh::generate(self::rod(), new Vec3(0.0, 0.0, 1.0), 16, 0.1, 0.1, 4);

        self::assertSame(0, MeshChecks::unmatchedEdges($tube));
        self::assertLessThan(0.0, MeshChecks::signedVolume($tube));
        self::assertTrue(MeshChecks::isFiniteWithUnitNormals($tube));

        $again = $tube->withSmoothNormals();
        $agreeing = 0;
        foreach (array_chunk($tube->normals, 3) as $i => [$x, $y, $z]) {
            $dot = $x * $again->normals[$i * 3] + $y * $again->normals[$i * 3 + 1] + $z * $again->normals[$i * 3 + 2];
            $agreeing += $dot > 0.7 ? 1 : 0;
        }
        // Only the duplicated seam column and the poles differ.
        self::assertGreaterThan($tube->vertexCount() * 0.9, $agreeing);
    }
}
