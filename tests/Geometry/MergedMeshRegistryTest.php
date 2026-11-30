<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MergedMeshRegistry;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;

final class MergedMeshRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        MeshRegistry::clear();
        MeshRegistry::register('part', BoxMesh::generate(1.0, 1.0, 1.0)
            ->withBoundsPoints(new Vec3(-50.0, -50.0, -50.0), new Vec3(50.0, 50.0, 50.0)));
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
    }

    /** @return list<array{string, Mat4}> */
    private static function parts(float $second = 5.0): array
    {
        return [['part', Mat4::translation(1.0, 0.0, 0.0)], ['part', Mat4::translation($second, 2.0, 0.0)]];
    }

    public function testMergesThePlacedPartsWithoutTheirBoundsPoints(): void
    {
        self::assertTrue(MergedMeshRegistry::register('all', self::parts()));
        $mesh = MeshRegistry::get('all');

        self::assertNotNull($mesh);
        self::assertSame(48, $mesh->vertexCount());
        self::assertSame(24, $mesh->triangleCount());
        $xs = array_column(array_chunk($mesh->vertices, 3), 0);
        self::assertSame([0.5, 5.5], [min($xs), max($xs)]);
    }

    public function testTheBoundsBoxIsAppended(): void
    {
        MergedMeshRegistry::register('all', self::parts(), new Vec3(-10.0, -1.0, -10.0), new Vec3(10.0, 20.0, 10.0));
        $mesh = MeshRegistry::get('all');

        self::assertNotNull($mesh);
        self::assertSame(50, $mesh->vertexCount());
        self::assertSame([-10.0, -1.0, -10.0, 10.0, 20.0, 10.0], array_slice($mesh->vertices, -6));
    }

    public function testUnchangedContentIsNotRegisteredAgain(): void
    {
        MergedMeshRegistry::register('all', self::parts());
        $version = MeshRegistry::version('all');

        self::assertFalse(MergedMeshRegistry::register('all', self::parts()));
        self::assertSame($version, MeshRegistry::version('all'));
    }

    public function testEveryChangeRegistersAgain(): void
    {
        MergedMeshRegistry::register('all', self::parts());

        self::assertTrue(MergedMeshRegistry::register('all', self::parts(5.0000001)), 'a moved part');
        self::assertTrue(MergedMeshRegistry::register('all', [self::parts()[0]]), 'a removed part');
        self::assertTrue(MergedMeshRegistry::register('all', [self::parts()[0]], new Vec3(-9.0, 0.0, -9.0), new Vec3(9.0, 9.0, 9.0)), 'bounds');
        MeshRegistry::register('part', BoxMesh::generate(2.0, 2.0, 2.0));
        self::assertTrue(MergedMeshRegistry::register('all', [self::parts()[0]], new Vec3(-9.0, 0.0, -9.0), new Vec3(9.0, 9.0, 9.0)), 'a new source mesh');
    }

    public function testRebuildsAfterTheRegistryWasClearedOrTheIdTakenOver(): void
    {
        $part = BoxMesh::generate(1.0, 1.0, 1.0);
        MeshRegistry::register('part', $part);
        MergedMeshRegistry::register('all', self::parts());
        MeshRegistry::clear();
        MeshRegistry::register('part', $part);
        self::assertTrue(MergedMeshRegistry::register('all', self::parts()));
        MeshRegistry::register('all', $part);
        self::assertTrue(MergedMeshRegistry::register('all', self::parts()));
    }

    public function testNoPartsGiveAnEmptyMesh(): void
    {
        self::assertTrue(MergedMeshRegistry::register('none', []));
        self::assertSame(0, MeshRegistry::get('none')?->triangleCount());
        self::assertFalse(MergedMeshRegistry::register('none', []));
    }

    public function testAnUnknownPartIsAnError(): void
    {
        $this->expectException(LogicException::class);
        MergedMeshRegistry::register('all', [['nowhere', Mat4::identity()]]);
    }

    public function testOneCornerAloneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MergedMeshRegistry::register('all', self::parts(), new Vec3(0.0, 0.0, 0.0));
    }
}
