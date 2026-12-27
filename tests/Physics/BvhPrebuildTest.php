<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Physics;

use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\SphereMesh;
use PHPolygon\Math\Vec3;
use PHPolygon\Physics\BVH;
use PHPolygon\Physics\BvhPrebuild;
use PHPolygon\Thread\ParallelCapability;

/**
 * Collider trees built in worker threads while the main thread creates the world: the tree a worker
 * hands back must be the one the main thread would have built, and everything that did not come from
 * a worker says so (null), so the caller builds it itself.
 */
final class BvhPrebuildTest extends TestCase
{
    private ?BvhPrebuild $prebuild = null;

    protected function tearDown(): void
    {
        $this->prebuild?->stop();
    }

    public function testAWorkerBuildsTheSameTreeAsTheMainThread(): void
    {
        $prebuild = $this->withWorkers();
        $ball = SphereMesh::generate(3.0, 24, 32);
        $small = SphereMesh::generate(1.0, 6, 8);

        $prebuild->add('ball', $ball);
        $prebuild->add('small', $small);
        $first = $prebuild->take('small', $small);
        $second = $prebuild->take('ball', $ball);

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertSame(serialize(BVH::fromMesh($small->vertices, $small->indices)), serialize($first));
        self::assertSame(serialize(BVH::fromMesh($ball->vertices, $ball->indices)), serialize($second));
        self::assertSame(2, $prebuild->taken());
    }

    public function testAnOffsetMovesTheVerticesBeforeTheTreeIsBuilt(): void
    {
        $prebuild = $this->withWorkers();
        $mesh = SphereMesh::generate(2.0, 8, 12);
        $offset = new Vec3(1200.0, -3.5, 7.25);
        $moved = $mesh->vertices;
        for ($i = 0, $n = count($moved); $i + 2 < $n; $i += 3) {
            $moved[$i] += $offset->x;
            $moved[$i + 1] += $offset->y;
            $moved[$i + 2] += $offset->z;
        }

        $prebuild->add('moved', $mesh, $offset);
        $tree = $prebuild->take('moved', $mesh, $offset);

        self::assertNotNull($tree);
        self::assertSame(serialize(BVH::fromMesh($moved, $mesh->indices)), serialize($tree));
    }

    public function testATreeOfAnotherMeshOrPlaceIsNotHandedOut(): void
    {
        $prebuild = $this->withWorkers();
        $mesh = SphereMesh::generate(1.0, 6, 8);
        $replacement = SphereMesh::generate(2.0, 6, 8);
        $prebuild->add('a', $mesh);
        $prebuild->add('b', $mesh);

        self::assertNull($prebuild->take('a', $replacement), 'the mesh was registered anew since');
        self::assertNull($prebuild->take('b', $mesh, new Vec3(1.0, 0.0, 0.0)), 'asked for elsewhere');
        self::assertNull($prebuild->take('never added', $mesh));
    }

    public function testEachTreeIsHandedOutOnce(): void
    {
        $prebuild = $this->withWorkers();
        $mesh = SphereMesh::generate(1.0, 6, 8);
        $prebuild->add('a', $mesh);

        self::assertNotNull($prebuild->take('a', $mesh));
        self::assertNull($prebuild->take('a', $mesh));
    }

    public function testAKeyAddedAgainNeverGetsTheTreeOfItsEarlierMesh(): void
    {
        $prebuild = $this->withWorkers();
        $old = SphereMesh::generate(1.0, 6, 8);
        $new = SphereMesh::generate(5.0, 12, 16);
        $expected = serialize(BVH::fromMesh($new->vertices, $new->indices));

        // Refused while the old job may still run, then asked for and added anew.
        $prebuild->add('a', $old);
        self::assertNull($prebuild->take('a', $new));
        $prebuild->add('a', $new);
        $tree = $prebuild->take('a', $new);
        self::assertNotNull($tree);
        self::assertSame($expected, serialize($tree));

        // The same with the old result already received.
        $prebuild->add('b', $old);
        $prebuild->add('wait', $old);
        self::assertNotNull($prebuild->take('wait', $old));
        self::assertNull($prebuild->take('b', $new));
        $prebuild->add('b', $new);
        $tree = $prebuild->take('b', $new);
        self::assertNotNull($tree);
        self::assertSame($expected, serialize($tree));
    }

    public function testATreeBroughtBackTakesAboutAsMuchMemoryAsABuiltOne(): void
    {
        $mesh = SphereMesh::generate(10.0, 100, 160);
        $before = memory_get_usage();
        $built = BVH::fromMesh($mesh->vertices, $mesh->indices);
        $builtBytes = memory_get_usage() - $before;
        $blob = serialize($built);

        $before = memory_get_usage();
        $copy = unserialize($blob);
        $copyBytes = memory_get_usage() - $before;

        self::assertInstanceOf(BVH::class, $copy);
        self::assertLessThan($builtBytes * 1.1, $copyBytes);
        self::assertSame($blob, serialize($copy));
    }

    public function testStopForgetsWhatWasAdded(): void
    {
        $prebuild = $this->withWorkers();
        $mesh = SphereMesh::generate(1.0, 6, 8);
        $prebuild->add('a', $mesh);
        $prebuild->stop();

        self::assertNull($prebuild->take('a', $mesh));
    }

    public function testWithoutWorkersTheCallerBuildsItself(): void
    {
        $this->prebuild = new BvhPrebuild(workers: 0);
        $mesh = new MeshData([0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0], [0.0, 1.0, 0.0, 0.0, 1.0, 0.0, 0.0, 1.0, 0.0], [0.0, 0.0, 1.0, 0.0, 0.0, 1.0], [0, 1, 2]);

        $this->prebuild->add('a', $mesh);

        self::assertNull($this->prebuild->take('a', $mesh));
        self::assertSame(0, $this->prebuild->taken());
    }

    private function withWorkers(): BvhPrebuild
    {
        if (!ParallelCapability::isAvailable()) {
            self::markTestSkipped('ext-parallel is not available');
        }

        return $this->prebuild = new BvhPrebuild(workers: 2);
    }
}
