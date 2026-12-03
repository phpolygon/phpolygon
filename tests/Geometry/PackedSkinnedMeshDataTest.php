<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use PHPUnit\Framework\TestCase;
use PHPolygon\Animation\PoseRig;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Geometry\PackedSkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshRegistry;
use PHPolygon\Geometry\SphereMesh;
use PHPolygon\Math\Vec3;

final class PackedSkinnedMeshDataTest extends TestCase
{
    protected function tearDown(): void
    {
        SkinnedMeshRegistry::clear();
    }

    private static function skin(): SkinnedMeshData
    {
        $rig = (new PoseRig())->joint('a', null, new Vec3(0.0, 0.0, 0.0))->joint('b', 'a', new Vec3(0.0, 0.25, 0.0));
        $mesh = SphereMesh::generate(0.5, 8, 8);
        $influences = [];
        for ($i = 0; $i < $mesh->vertexCount(); $i++) {
            $influences[] = ['a' => 3.0, 'b' => 1.0 + $i % 2];
        }

        return SkinnedMeshData::fromInfluences($mesh, $influences, $rig);
    }

    /** @return list<float> */
    private static function floats(string $bytes): array
    {
        $u = unpack('g*', $bytes);
        self::assertNotFalse($u);

        return array_values($u);
    }

    private static function f32(float $v): float
    {
        return self::floats(pack('g', $v))[0];
    }

    public function testRoundTripRoundsToFloat32Only(): void
    {
        $skin = self::skin();
        $back = PackedSkinnedMeshData::fromSkinnedMeshData($skin)->toSkinnedMeshData();

        self::assertSame($skin->joints, $back->joints);
        self::assertSame($skin->jointNames, $back->jointNames);
        self::assertSame($skin->inverseBind, $back->inverseBind);
        self::assertSame(array_map(self::f32(...), $skin->weights), $back->weights);
        self::assertSame(array_map(static fn ($v): float => self::f32((float) $v), $skin->mesh->vertices), $back->mesh->vertices);
        self::assertSame($skin->mesh->indices, $back->mesh->indices);
    }

    public function testGpuVertexBytesAreTheSkinnedLayout(): void
    {
        $skin = self::skin();
        $packed = PackedSkinnedMeshData::fromSkinnedMeshData($skin);
        $bytes = $packed->gpuVertexBytes();

        self::assertSame($packed->vertexCount() * PackedSkinnedMeshData::GPU_STRIDE, strlen($bytes));
        $v = 5;
        $expected = [
            ...array_slice($skin->mesh->vertices, $v * 3, 3),
            ...array_slice($skin->mesh->normals, $v * 3, 3),
            ...array_slice($skin->mesh->uvs, $v * 2, 2),
            ...array_map(floatval(...), array_slice($skin->joints, $v * 4, 4)),
            ...array_slice($skin->weights, $v * 4, 4),
        ];
        self::assertSame(
            array_map(static fn ($f): float => self::f32((float) $f), $expected),
            self::floats(substr($bytes, $v * 64, 64)),
        );
    }

    public function testMissingNormalsAndUvsAreFilled(): void
    {
        $mesh = PackedMeshData::fromArrays([0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0, 0.0], [], [], [0, 1, 2]);
        $packed = new PackedSkinnedMeshData($mesh, str_repeat("\0\0\0\0", 3), str_repeat(pack('g4', 1, 0, 0, 0), 3), ['a'], [array_fill(0, 16, 0.0)]);

        self::assertSame([0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0], array_slice(self::floats($packed->gpuVertexBytes()), 0, 8));
    }

    public function testAJointIndexOutOfRangeIsRefused(): void
    {
        $good = PackedSkinnedMeshData::fromSkinnedMeshData(self::skin());
        $joints = $good->joints;
        $joints[7] = chr(2);
        $this->expectException(\InvalidArgumentException::class);
        new PackedSkinnedMeshData($good->mesh, $joints, $good->weights, $good->jointNames, $good->inverseBind);
    }

    public function testAPackedRegistrationBuildsArraysOnlyWhenAsked(): void
    {
        $skin = self::skin();
        $packed = PackedSkinnedMeshData::fromSkinnedMeshData($skin);
        SkinnedMeshRegistry::register('arrays', $skin);
        SkinnedMeshRegistry::registerPacked('bytes', $packed, null, $packed->gpuVertexBytes());

        self::assertTrue(SkinnedMeshRegistry::has('bytes'));
        self::assertSame(1, SkinnedMeshRegistry::version('bytes'));
        self::assertSame($skin->jointNames, SkinnedMeshRegistry::jointNames('bytes'));
        self::assertSame(SkinnedMeshRegistry::skeletonKey('arrays'), SkinnedMeshRegistry::skeletonKey('bytes'));
        $a = SkinnedMeshRegistry::sphere('arrays');
        $b = SkinnedMeshRegistry::sphere('bytes');
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertEqualsWithDelta($a, $b, 1e-6);
        self::assertNotNull(SkinnedMeshRegistry::gpuVertices('bytes'));
        SkinnedMeshRegistry::releaseGpuVertices('bytes');
        self::assertNull(SkinnedMeshRegistry::gpuVertices('bytes'));
        self::assertFalse(SkinnedMeshRegistry::hasArrays('bytes'));
        self::assertSame($skin->joints, SkinnedMeshRegistry::get('bytes')?->joints);
        self::assertTrue(SkinnedMeshRegistry::hasArrays('bytes'));

        SkinnedMeshRegistry::register('bytes', $skin);
        self::assertNull(SkinnedMeshRegistry::packed('bytes'));
    }
}
