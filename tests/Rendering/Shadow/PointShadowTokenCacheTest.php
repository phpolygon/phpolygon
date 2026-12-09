<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering\Shadow;

use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Rendering\Shadow\PointShadowTokenCache;

/**
 * The tokens of a shadowed point light are kept while everything they read is unchanged.
 * The frame key here is shaped like the renderer's: a record counter, the mesh generation,
 * wind and the batches in reach with their bytes and look.
 */
final class PointShadowTokenCacheTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function key(int $records = 1, mixed $meshes = 1, float $wind = 0.0, string $bytes = 'AAAA', bool $sways = false, float $dapple = 0.0): array
    {
        return [
            'records' => $records,
            'meshes' => $meshes,
            'wind' => $wind,
            'motion' => false,
            'switches' => [true, false],
            'batches' => [['bush', 1, $bytes, $sways, $dapple]],
        ];
    }

    private static function light(float $x = 1.0): string
    {
        return PointShadowTokenCache::lightKey($x, 2.0, 3.0, 10.0);
    }

    public function testASecondFrameWithTheSameKeyTakesTheTokensFromTheCache(): void
    {
        $cache = new PointShadowTokenCache();
        $cache->begin(self::key());
        self::assertNull($cache->get(self::light()));
        $cache->put(self::light(), 'tokens;');

        $cache->begin(self::key());

        self::assertSame('tokens;', $cache->get(self::light()));
    }

    public function testALightThatMovedIsNotInTheCache(): void
    {
        $cache = new PointShadowTokenCache();
        $cache->begin(self::key());
        $cache->put(self::light(1.0), 'a');
        $cache->begin(self::key());

        self::assertNull($cache->get(self::light(1.0000001)));
        self::assertSame('a', $cache->get(self::light(1.0)));
    }

    public function testACasterThatMovedChangesTheRecordCounterAndDropsEverything(): void
    {
        $cache = new PointShadowTokenCache();
        $cache->begin(self::key(records: 1));
        $cache->put(self::light(), 'a');

        $cache->begin(self::key(records: 2));

        self::assertNull($cache->get(self::light()));
    }

    public function testChangedInstanceBytesOfABatchDropEverything(): void
    {
        $cache = new PointShadowTokenCache();
        $cache->begin(self::key(bytes: 'AAAA'));
        $cache->put(self::light(), 'a');

        $cache->begin(self::key(bytes: 'AAAB'));

        self::assertNull($cache->get(self::light()));
    }

    public function testAChangedMaterialLookOfABatchDropsEverything(): void
    {
        $cache = new PointShadowTokenCache();
        $cache->begin(self::key(sways: false, dapple: 0.0));
        $cache->put(self::light(), 'a');
        $cache->begin(self::key(sways: true, dapple: 0.0));
        self::assertNull($cache->get(self::light()));

        $cache->put(self::light(), 'b');
        $cache->begin(self::key(sways: true, dapple: 0.4));
        self::assertNull($cache->get(self::light()));
    }

    public function testWindChangesTheKeyBecauseASwayingCasterLeansIntoReach(): void
    {
        $cache = new PointShadowTokenCache();
        $cache->begin(self::key(wind: 0.5));
        $cache->put(self::light(), 'a');

        $cache->begin(self::key(wind: 0.6));

        self::assertNull($cache->get(self::light()));
    }

    public function testAMeshVersionBumpOrAClearDropsEverything(): void
    {
        MeshRegistry::clear();
        MeshRegistry::register('bush', BoxMesh::generate(1.0, 1.0, 1.0));
        // Shaped like the renderer's key: the removal generation and the version of each mesh in reach.
        $meshKey = static fn (): array => [MeshRegistry::removalGeneration(), ['bush' => MeshRegistry::version('bush')]] ; $cache = new PointShadowTokenCache() ; $cache->begin(self::key(meshes: $meshKey())) ; $cache->put(self::light(), 'a') ; $cache->begin(self::key(meshes: $meshKey())) ; self::assertSame('a', $cache->get(self::light()), 'unchanged meshes keep the tokens') ; MeshRegistry::register('bush', BoxMesh::generate(2.0, 2.0, 2.0)) ; $cache->begin(self::key(meshes: $meshKey())) ; self::assertNull($cache->get(self::light()), 'a re-registered mesh drops them') ; // A clear resets the versions: the same id registered again has the version it had before,
        // only the removal generation tells the two meshes apart.
        $cache->put(self::light(), 'b') ; MeshRegistry::clear() ; MeshRegistry::register('bush', BoxMesh::generate(3.0, 3.0, 3.0)) ; MeshRegistry::register('bush', BoxMesh::generate(4.0, 4.0, 4.0)) ; $cache->begin(self::key(meshes: $meshKey())) ; self::assertNull($cache->get(self::light())) ; MeshRegistry::clear() ; }
    public function testAFrameThatCannotBeKeyedCachesNothingAndForgetsWhatWasKept(): void
    {
        $cache = new PointShadowTokenCache();
        $cache->begin(self::key());
        $cache->put(self::light(), 'a');

        $cache->begin(null);
        $cache->put(self::light(), 'b');

        self::assertFalse($cache->active());
        self::assertNull($cache->get(self::light()));
        // The next keyed frame starts empty: the unkeyed frame in between may have changed anything.
        $cache->begin(self::key());
        self::assertNull($cache->get(self::light()));
    }

    public function testALightThatMovesEveryFrameDoesNotGrowTheTableWithoutEnd(): void
    {
        $cache = new PointShadowTokenCache();
        $cache->begin(self::key());
        for ($i = 0; $i < PointShadowTokenCache::MAX_LIGHTS + 10; $i++) {
            $cache->put(self::light((float) $i), 't' . $i);
        }

        // The table was dropped once it was full: the oldest light is gone, the newest is there.
        self::assertNull($cache->get(self::light(0.0)));
        self::assertSame('t' . (PointShadowTokenCache::MAX_LIGHTS + 9), $cache->get(self::light((float) (PointShadowTokenCache::MAX_LIGHTS + 9))));
    }

    public function testForgetEmptiesTheCache(): void
    {
        $cache = new PointShadowTokenCache();
        $cache->begin(self::key());
        $cache->put(self::light(), 'a');

        $cache->forget();
        $cache->begin(self::key());

        self::assertNull($cache->get(self::light()));
    }
}
