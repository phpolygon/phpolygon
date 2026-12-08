<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use PHPolygon\Geometry\Hand\FingerShape;
use PHPolygon\Geometry\Hand\HandMesh;
use PHPolygon\Geometry\Hand\HandShape;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\TubeStation;
use PHPolygon\Math\Vec3;
use PHPUnit\Framework\TestCase;

final class HandMeshTest extends TestCase
{
    private static ?MeshData $hand = null;

    /** The generation takes a few seconds, so the tests share one hand. */
    private static function hand(): MeshData
    {
        return self::$hand ??= HandMesh::generate(HandShape::relaxed(), 2600);
    }

    public function testStaysWithinTheBudgetPlusNails(): void
    {
        self::assertLessThanOrEqual(2600 + 5 * 90, self::hand()->triangleCount());
        self::assertGreaterThan(1500, self::hand()->triangleCount());
    }

    public function testEveryEdgeHasAPartner(): void
    {
        self::assertSame(0, MeshChecks::unmatchedEdges(self::hand()));
    }

    public function testIsWoundLikeALathe(): void
    {
        self::assertLessThan(0.0, MeshChecks::signedVolume(self::hand()));
        self::assertTrue(MeshChecks::isFiniteWithUnitNormals(self::hand()));
    }

    public function testHasTheSizeAndSidesOfARightHand(): void
    {
        [$min, $max] = MeshChecks::bounds(self::hand());

        self::assertEqualsWithDelta(0.185, -$min[1], 0.02, 'fingertips below the wrist');
        self::assertGreaterThan(0.0, $max[1], 'the palm nests above the wrist');
        self::assertGreaterThan(-$min[2], $max[2], 'the thumb reaches toward +Z');
    }

    public function testACuffGrowsTheSkinUpTheArmAndStaysClosed(): void
    {
        $cuff = [
            TubeStation::ellipse(new Vec3(0.0, 0.07, 0.0), 0.022, 0.027),
            TubeStation::ellipse(new Vec3(0.0, -0.008, 0.0), 0.018, 0.025),
        ];
        $mesh = HandMesh::generate(HandShape::relaxed()->withCuff($cuff), 2600);

        self::assertSame(0, MeshChecks::unmatchedEdges($mesh));
        self::assertGreaterThan(0.07, MeshChecks::bounds($mesh)[1][1], 'reaches past the top station');
        self::assertEqualsWithDelta(
            MeshChecks::bounds(self::hand())[0][1],
            MeshChecks::bounds($mesh)[0][1],
            0.003,
            'the fingers are untouched',
        );
    }

    public function testRejectsAFingerWithMismatchedChains(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FingerShape(Vec3::zero(), [0.03], [new Vec3(0.0, -1.0, 0.0)], [0.01], new Vec3(1.0, 0.0, 0.0));
    }
}
