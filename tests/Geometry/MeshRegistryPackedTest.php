<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Rendering\BatchBounds;
use PHPolygon\Rendering\MeshBounds;

final class MeshRegistryPackedTest extends TestCase
{
    protected function setUp(): void
    {
        MeshRegistry::clear();
        BatchBounds::clearCache();
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
        BatchBounds::clearCache();
    }

    public function testPackedStaysPackedUntilSomeoneAsksForArrays(): void
    {
        $packed = PackedMeshData::fromMeshData(BoxMesh::generate(2.0, 2.0, 2.0));
        MeshRegistry::registerPacked('p', $packed);

        self::assertTrue(MeshRegistry::has('p'));
        self::assertSame($packed, MeshRegistry::packed('p'));
        self::assertSame(1, MeshRegistry::packedCount());
        self::assertSame(0, MeshRegistry::materialisedCount());
        self::assertSame(['p'], MeshRegistry::ids());
        self::assertSame(1, MeshRegistry::version('p'));

        $mesh = MeshRegistry::get('p');
        self::assertNotNull($mesh);
        self::assertSame(24, $mesh->vertexCount());
        self::assertNull(MeshRegistry::packed('p'), 'unpacked once, the packed form is dropped');
        self::assertSame(1, MeshRegistry::materialisedCount());
        self::assertSame($mesh, MeshRegistry::get('p'), 'kept, not unpacked again');
    }

    public function testPerFrameConsumersDoNotUnpack(): void
    {
        MeshRegistry::registerPacked('p', PackedMeshData::fromMeshData(BoxMesh::generate(2.0, 2.0, 2.0)));

        self::assertEqualsWithDelta(sqrt(3.0), (float) BatchBounds::meshRadius('p'), 1e-5);
        $sphere = MeshBounds::localSphere('p');
        self::assertNotNull($sphere);
        self::assertEqualsWithDelta(sqrt(3.0), $sphere['radius'], 1e-5);
        self::assertEqualsWithDelta(0.0, $sphere['cx'], 1e-6);

        self::assertSame(0, MeshRegistry::materialisedCount(), 'bounds were measured on the packed bytes');
        self::assertSame(1, MeshRegistry::packedCount());
    }

    public function testPackedRadiusAndSphereAgreeWithTheArrayPath(): void
    {
        $data = BoxMesh::generate(1.0, 3.0, 2.0);
        $packed = PackedMeshData::fromMeshData($data);
        MeshRegistry::register('a', $data);
        MeshRegistry::registerPacked('b', $packed);

        self::assertEqualsWithDelta((float) BatchBounds::meshRadius('a'), (float) BatchBounds::meshRadius('b'), 1e-5);
        $a = MeshBounds::localSphere('a');
        $b = MeshBounds::localSphere('b');
        self::assertNotNull($a);
        self::assertNotNull($b);
        foreach (['cx', 'cy', 'cz', 'radius'] as $k) {
            self::assertEqualsWithDelta($a[$k], $b[$k], 1e-5, $k);
        }
    }

    public function testUnregisterDropsEveryFormAndMovesTheCounters(): void
    {
        MeshRegistry::registerPacked('p', PackedMeshData::fromMeshData(BoxMesh::generate(1.0, 1.0, 1.0)), 'gpu');
        MeshRegistry::register('e', BoxMesh::generate(1.0, 1.0, 1.0));
        MeshRegistry::registerLazy('l', static fn () => BoxMesh::generate(1.0, 1.0, 1.0));
        self::assertSame('gpu', MeshRegistry::gpuVertices('p'));

        $generation = MeshRegistry::removalGeneration();
        $version = MeshRegistry::version('p');
        self::assertTrue(MeshRegistry::unregister('p'));
        self::assertTrue(MeshRegistry::unregister('e'));
        self::assertTrue(MeshRegistry::unregister('l'));
        self::assertFalse(MeshRegistry::unregister('nope'));

        self::assertSame($generation + 3, MeshRegistry::removalGeneration());
        self::assertSame([], MeshRegistry::ids());
        self::assertFalse(MeshRegistry::has('p'));
        self::assertNull(MeshRegistry::get('p'));
        self::assertNull(MeshRegistry::gpuVertices('p'));
        self::assertGreaterThan($version, MeshRegistry::version('p'), 'a cache keyed by version misses');
    }

    public function testReRegisteringAnEagerMeshDropsItsPackedForm(): void
    {
        MeshRegistry::registerPacked('p', PackedMeshData::fromMeshData(BoxMesh::generate(1.0, 1.0, 1.0)));
        MeshRegistry::register('p', BoxMesh::generate(2.0, 2.0, 2.0));
        self::assertNull(MeshRegistry::packed('p'));
        self::assertSame(0, MeshRegistry::packedCount());
    }
}
