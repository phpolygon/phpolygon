<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BeamMesh;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\CylinderMesh;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Math\Vec3;

/** The part helpers composed meshes are built from: placed boxes, beams, wheels, bounds points. */
final class ComposedPartMeshTest extends TestCase
{
    /** @return array{Vec3, Vec3} */
    private static function bounds(MeshData $mesh): array
    {
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];
        foreach (array_chunk($mesh->vertices, 3) as $v) {
            for ($a = 0; $a < 3; $a++) {
                $min[$a] = min($min[$a], $v[$a]);
                $max[$a] = max($max[$a], $v[$a]);
            }
        }

        return [new Vec3(...$min), new Vec3(...$max)];
    }

    private static function assertBounds(Vec3 $min, Vec3 $max, MeshData $mesh): void
    {
        [$a, $b] = self::bounds($mesh);
        foreach ([[$min, $a], [$max, $b]] as [$expected, $actual]) {
            self::assertEqualsWithDelta($expected->x, $actual->x, 1e-9);
            self::assertEqualsWithDelta($expected->y, $actual->y, 1e-9);
            self::assertEqualsWithDelta($expected->z, $actual->z, 1e-9);
        }
    }

    public function testBoxAtACentre(): void
    {
        self::assertBounds(new Vec3(0.0, 1.0, -4.0), new Vec3(2.0, 5.0, 2.0), BoxMesh::at(2.0, 4.0, 6.0, new Vec3(1.0, 3.0, -1.0)));
    }

    public function testCylinderAlongX(): void
    {
        // Four segments put ring vertices on the Y and Z extremes.
        $mesh = CylinderMesh::alongX(0.5, 3.0, 4, new Vec3(1.0, 2.0, 3.0));
        self::assertBounds(new Vec3(-0.5, 1.5, 2.5), new Vec3(2.5, 2.5, 3.5), $mesh);
    }

    public function testBeamRunsFromPointToPoint(): void
    {
        $from = new Vec3(1.0, 1.0, 1.0);
        $to = new Vec3(4.0, 5.0, 13.0);
        $mesh = BeamMesh::generate($from, $to, 0.2);
        $way = $to->sub($from);
        $length = $way->length();
        $axis = $way->mul(1.0 / $length);

        self::assertSame(24, $mesh->vertexCount());
        foreach (array_chunk($mesh->vertices, 3) as $v) {
            $rel = (new Vec3(...$v))->sub($from);
            $along = $rel->dot($axis);
            // Every corner sits on one of the two end planes, half a diagonal from the axis.
            self::assertEqualsWithDelta($along < $length / 2 ? 0.0 : $length, $along, 1e-9);
            self::assertEqualsWithDelta(0.1 * M_SQRT2, $rel->sub($axis->mul($along))->length(), 1e-9);
        }
    }

    public function testAnUprightBeam(): void
    {
        $mesh = BeamMesh::generate(new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 2.0, 0.0), 0.2);
        self::assertBounds(new Vec3(-0.1, 0.0, -0.1), new Vec3(0.1, 2.0, 0.1), $mesh);
    }

    public function testBoundsPointsWidenTheVertexArrayWithoutDrawingAnything(): void
    {
        $box = BoxMesh::generate(1.0, 1.0, 1.0);
        $padded = $box->withBoundsPoints(new Vec3(-2.0, -3.0, 0.0), new Vec3(2.0, 3.0, 0.0));

        self::assertSame(26, $padded->vertexCount());
        self::assertSame($box->indices, $padded->indices);
        self::assertCount(26 * 3, $padded->normals);
        self::assertCount(26 * 2, $padded->uvs);
        self::assertBounds(new Vec3(-2.0, -3.0, -0.5), new Vec3(2.0, 3.0, 0.5), $padded);
        self::assertEquals($box, $padded->withoutUnusedTail());
    }

    public function testBoundsPointsKeepTangentsInStep(): void
    {
        $box = BoxMesh::generate(1.0, 1.0, 1.0)->withComputedTangents();
        $padded = $box->withBoundsPoints(new Vec3(-2.0, -2.0, -2.0), new Vec3(2.0, 2.0, 2.0));

        self::assertNotNull($padded->tangents);
        self::assertCount(26 * 4, $padded->tangents);
        self::assertSame($box->tangents, $padded->withoutUnusedTail()->tangents);
    }

    public function testTrimmingLeavesAFullMeshAloneAndEmptiesOneWithoutTriangles(): void
    {
        $box = BoxMesh::generate(1.0, 1.0, 1.0);
        self::assertSame($box, $box->withoutUnusedTail());
        self::assertSame(0, (new MeshData([0.0, 0.0, 0.0], [0.0, 1.0, 0.0], [0.0, 0.0], []))->withoutUnusedTail()->vertexCount());
    }
}
