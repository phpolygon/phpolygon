<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPolygon\Component\DirectionalLight;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\StaticChunks;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\Transform3DSystem;

/**
 * Static chunks (Rendering\StaticChunks): the drawn set of a chunked world against the same world
 * drawn per entity, the rebuild triggers, and the cases that must NOT use the cache.
 */
final class StaticChunksTest extends TestCase
{
    private NullRenderer3D $spy;

    protected function setUp(): void
    {
        $this->spy = new class extends NullRenderer3D {
            /** @var list<object> */
            public array $commands = [];

            public function render(RenderCommandList $commandList): void
            {
                $this->commands = $commandList->getCommands();
            }
        };
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MeshRegistry::register('tall', BoxMesh::generate(1.0, 4.0, 1.0));
        MaterialRegistry::register('a', new Material(albedo: new Color(1.0, 0.0, 0.0)));
        MaterialRegistry::register('b', new Material(albedo: new Color(0.0, 1.0, 0.0)));
        MaterialRegistry::register('glass', new Material(albedo: new Color(0.5, 0.5, 1.0), alpha: 0.5));
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
    }

    /** Camera at the origin looking down -Z; the far plane reaches 500 m. */
    private static function camera(): SetCamera
    {
        return new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 0.0, -1.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 500.0),
        );
    }

    /** @return array{0: World, 1: Transform3DSystem} */
    private function world(bool $sun = false): array
    {
        $world = new World();
        $transforms = new Transform3DSystem();
        $world->addSystem($transforms);
        if ($sun) {
            $world->createEntity()->attach(new DirectionalLight(new Vec3(0.0, -1.0, 0.0), new Color(1.0, 1.0, 1.0), 1.0));
        }

        return [$world, $transforms];
    }

    private function addMesh(World $world, float $x, float $z, string $mesh = 'box', string $material = 'a', bool $batchable = false, bool $cast = true): int
    {
        $entity = $world->createEntity();
        $entity->attach(new Transform3D(new Vec3($x, 0.0, $z)));
        $entity->attach(new MeshRenderer($mesh, $material, $cast, true, false, $batchable));

        return $entity->id;
    }

    private function step(World $world, Transform3DSystem $transforms): void
    {
        $transforms->update($world, 0.016);
    }

    /**
     * What a frame submits.
     *
     * @return list<object>
     */
    private function render(World $world, ?RenderCommandList $into = null, ?Renderer3DSystem $system = null): array
    {
        $list = $into ?? new RenderCommandList();
        $list->add(self::camera());
        ($system ?? new Renderer3DSystem($this->spy, $list))->render($world);

        return $this->spy->commands;
    }

    /**
     * One line per drawn instance: "mesh|material|x,z|shadowOnly".
     *
     * @param list<object> $commands
     * @return list<string> sorted
     */
    private static function drawn(array $commands, bool $withShadowOnly = true): array
    {
        $out = [];
        foreach ($commands as $cmd) {
            if ($cmd instanceof DrawMesh) {
                $m = $cmd->modelMatrix->toArray();
                $out[] = sprintf('%s|%s|%.1f,%.1f|%s', $cmd->meshId, $cmd->materialId, $m[12], $m[14], $withShadowOnly && $cmd->shadowOnly ? 'S' : '-');
            } elseif ($cmd instanceof DrawMeshInstanced) {
                $floats = $cmd->matrices !== []
                    ? array_merge(...array_map(static fn (Mat4 $m): array => $m->toArray(), $cmd->matrices))
                    : array_values(unpack('g*', $cmd->packedMatrices) ?: []);
                for ($i = 0; $i < $cmd->effectiveInstanceCount(); $i++) {
                    $out[] = sprintf('%s|%s|%.1f,%.1f|%s', $cmd->meshId, $cmd->materialId, $floats[$i * 16 + 12], $floats[$i * 16 + 14], $withShadowOnly && $cmd->shadowOnly ? 'S' : '-');
                }
            }
        }
        sort($out);

        return $out;
    }

    /** @param list<object> $commands @return list<object> */
    private static function draws(array $commands): array
    {
        return array_values(array_filter($commands, static fn (object $c): bool => $c instanceof DrawMesh || $c instanceof DrawMeshInstanced));
    }

    /** A 4 x 4 field of boxes in front of the camera, in two meshes, two materials and one glass. */
    private function field(World $world, bool $batchable): array
    {
        $ids = [];
        for ($i = 0; $i < 16; $i++) {
            $material = $i % 5 === 0 ? 'glass' : ($i % 2 === 0 ? 'a' : 'b');
            $ids[] = $this->addMesh($world, ($i % 4) * 3.0 - 4.0, -10.0 - intdiv($i, 4) * 3.0, $i % 3 === 0 ? 'tall' : 'box', $material, $batchable);
        }

        return $ids;
    }

    /** @return array<string, array{0: bool, 1: bool}> */
    public static function modes(): array
    {
        return ['single draws' => [false, false], 'merged batches' => [true, false], 'group instancing' => [true, true]];
    }

    #[DataProvider('modes')]
    public function testChunkedWorldDrawsWhatTheEntityPathDraws(bool $batchable, bool $groupInstancing): void
    {
        [$plain, $plainT] = $this->world();
        $this->field($plain, $batchable);
        $this->step($plain, $plainT);
        $expected = self::drawn($this->render($plain));

        [$chunked, $chunkedT] = $this->world();
        $ids = $this->field($chunked, $batchable);
        $this->step($chunked, $chunkedT);
        StaticChunks::forWorld($chunked)->define('field', $ids, groupInstancing: $groupInstancing);
        $actual = self::drawn($this->render($chunked));

        self::assertCount(16, $expected);
        self::assertSame($expected, $actual);
    }

    public function testChunkedFrameReusesItsCommandObjectsAndBuildsOnce(): void
    {
        [$world, $transforms] = $this->world();
        $ids = $this->field($world, false);
        $this->step($world, $transforms);
        $chunks = StaticChunks::forWorld($world);
        $chunks->define('field', $ids);

        $first = self::draws($this->render($world));
        $second = self::draws($this->render($world));

        self::assertSame($first, $second, 'cached DrawMesh objects, not rebuilt per frame');
        self::assertSame(1, $chunks->buildCount('field'));
        self::assertSame(16, $chunks->memberCount());
    }

    public function testNoChunksMeansNoRegistryAndTheOrdinaryPath(): void
    {
        [$world, $transforms] = $this->world();
        $this->field($world, true);
        $this->step($world, $transforms);
        $this->render($world);

        self::assertNull(StaticChunks::existing($world));
    }

    public function testAChunkOutsideTheViewDrawsNothingAndOneInsideEverything(): void
    {
        [$world, $transforms] = $this->world();
        $near = [$this->addMesh($world, 0.0, -10.0), $this->addMesh($world, 2.0, -12.0)];
        $behind = [$this->addMesh($world, 0.0, 20.0), $this->addMesh($world, 2.0, 22.0)];
        $this->step($world, $transforms);
        $chunks = StaticChunks::forWorld($world);
        $chunks->define('near', $near);
        $chunks->define('behind', $behind);

        $drawn = self::drawn($this->render($world));

        self::assertSame(['box|a|0.0,-10.0|-', 'box|a|2.0,-12.0|-'], $drawn);
    }

    public function testAChunkBehindTheCameraStillCastsItsShadow(): void
    {
        [$world, $transforms] = $this->world(sun: true);
        $behind = [$this->addMesh($world, 0.0, 20.0), $this->addMesh($world, 2.0, 22.0), $this->addMesh($world, 4.0, 24.0, 'tall', 'b')];
        $this->step($world, $transforms);
        StaticChunks::forWorld($world)->define('behind', $behind);

        $commands = $this->render($world);

        self::assertSame(
            ['box|a|0.0,20.0|S', 'box|a|2.0,22.0|S', 'tall|b|4.0,24.0|S'],
            self::drawn($commands),
            'every member casts through the shadow-only records',
        );
        foreach (self::draws($commands) as $cmd) {
            self::assertTrue($cmd->shadowOnly);
        }
    }

    public function testShadowlessMembersAreNotShadowOnlyDrawn(): void
    {
        [$world, $transforms] = $this->world(sun: true);
        $behind = [$this->addMesh($world, 0.0, 20.0, cast: false), $this->addMesh($world, 2.0, 22.0, cast: false)];
        $this->step($world, $transforms);
        StaticChunks::forWorld($world)->define('behind', $behind);

        self::assertSame([], self::drawn($this->render($world)));
    }

    public function testAMovedMemberLeavesTheChunkAndKeepsItsMotionVector(): void
    {
        [$world, $transforms] = $this->world();
        $a = $this->addMesh($world, 0.0, -10.0);
        $b = $this->addMesh($world, 3.0, -10.0);
        $this->step($world, $transforms);
        $chunks = StaticChunks::forWorld($world);
        $chunks->define('c', [$a, $b]);
        $list = new RenderCommandList();
        $system = new Renderer3DSystem($this->spy, $list);
        $this->render($world, $list, $system);
        $list->clear();

        $world->getComponent($b, Transform3D::class)->position = new Vec3(5.0, 0.0, -10.0);
        $this->step($world, $transforms);
        $commands = $this->render($world, $list, $system);

        self::assertFalse($chunks->owns($b));
        self::assertTrue($chunks->owns($a));
        self::assertSame(1, $chunks->evictions('c'));
        self::assertSame(['box|a|0.0,-10.0|-', 'box|a|5.0,-10.0|-'], self::drawn($commands));
        $moved = array_values(array_filter(self::draws($commands), static fn (object $c): bool => $c instanceof DrawMesh && abs($c->modelMatrix->toArray()[12] - 5.0) < 0.01));
        self::assertCount(1, $moved);
        self::assertNull($moved[0]->prevModelMatrix, 'first frame as an entity: no history yet, like any entity not drawn last frame');

        $world->getComponent($b, Transform3D::class)->position = new Vec3(6.0, 0.0, -10.0);
        $this->step($world, $transforms);
        $commands = $this->render($world, $list, $system);
        $moved = array_values(array_filter(self::draws($commands), static fn (object $c): bool => $c instanceof DrawMesh && abs($c->modelMatrix->toArray()[12] - 6.0) < 0.01));
        self::assertCount(1, $moved);
        self::assertNotNull($moved[0]->prevModelMatrix, 'from the second frame on the mover carries its motion vector');
    }

    public function testMaterialChangeVisibilityToggleAndShadowFlagRebuildTheRecords(): void
    {
        [$world, $transforms] = $this->world();
        $a = $this->addMesh($world, 0.0, -10.0);
        $b = $this->addMesh($world, 3.0, -10.0);
        $this->step($world, $transforms);
        $chunks = StaticChunks::forWorld($world);
        $chunks->define('c', [$a, $b]);
        self::assertSame(['box|a|0.0,-10.0|-', 'box|a|3.0,-10.0|-'], self::drawn($this->render($world)));

        $world->getComponent($b, MeshRenderer::class)->materialId = 'b';
        self::assertSame(['box|a|0.0,-10.0|-', 'box|b|3.0,-10.0|-'], self::drawn($this->render($world)), 'material swap');

        $world->getComponent($a, MeshRenderer::class)->visible = false;
        self::assertSame(['box|b|3.0,-10.0|-'], self::drawn($this->render($world)), 'visible = false');

        $world->getComponent($a, MeshRenderer::class)->visible = true;
        self::assertSame(['box|a|0.0,-10.0|-', 'box|b|3.0,-10.0|-'], self::drawn($this->render($world)), 'visible = true again');

        $world->getComponent($b, MeshRenderer::class)->meshId = 'tall';
        self::assertSame(['box|a|0.0,-10.0|-', 'tall|b|3.0,-10.0|-'], self::drawn($this->render($world)), 'mesh swap');
        self::assertGreaterThanOrEqual(5, $chunks->buildCount('c'));
    }

    public function testADestroyedMemberDisappears(): void
    {
        [$world, $transforms] = $this->world();
        $a = $this->addMesh($world, 0.0, -10.0);
        $b = $this->addMesh($world, 3.0, -10.0);
        $this->step($world, $transforms);
        $chunks = StaticChunks::forWorld($world);
        $chunks->define('c', [$a, $b]);
        $this->render($world);

        $world->destroyEntity($b);

        self::assertSame(['box|a|0.0,-10.0|-'], self::drawn($this->render($world)));
        self::assertSame([$a], $chunks->members('c'));
    }

    public function testUnreportedChangesNeedInvalidate(): void
    {
        [$world, $transforms] = $this->world();
        $a = $this->addMesh($world, 0.0, -10.0);
        $b = $this->addMesh($world, 3.0, -10.0);
        $this->step($world, $transforms);
        $chunks = StaticChunks::forWorld($world);
        $chunks->define('c', [$a, $b]);
        $this->render($world);

        $world->setEntityDormant($b, true);
        self::assertCount(2, self::drawn($this->render($world)), 'dormancy is not reported');
        $chunks->invalidate('c');

        self::assertSame(['box|a|0.0,-10.0|-'], self::drawn($this->render($world)));
    }

    public function testReleaseReturnsTheMembersToTheEntityPath(): void
    {
        [$world, $transforms] = $this->world();
        $ids = [$this->addMesh($world, 0.0, -10.0), $this->addMesh($world, 3.0, -10.0)];
        $this->step($world, $transforms);
        $chunks = StaticChunks::forWorld($world);
        $chunks->define('c', $ids);
        $before = self::drawn($this->render($world));

        $chunks->release('c');

        self::assertSame(0, $chunks->count());
        self::assertFalse($chunks->owns($ids[0]));
        self::assertSame($before, self::drawn($this->render($world)));
    }

    public function testDefiningAgainReplacesTheChunk(): void
    {
        [$world, $transforms] = $this->world();
        $ids = [$this->addMesh($world, 0.0, -10.0), $this->addMesh($world, 3.0, -10.0)];
        $this->step($world, $transforms);
        $chunks = StaticChunks::forWorld($world);
        $chunks->define('c', $ids);
        $chunks->define('c', [$ids[0]]);

        self::assertSame(1, $chunks->count());
        self::assertSame(['box|a|0.0,-10.0|-', 'box|a|3.0,-10.0|-'], self::drawn($this->render($world)));
        self::assertFalse($chunks->owns($ids[1]));
    }

    public function testAnEntityDefinedIntoAnotherChunkLeavesTheFirstOne(): void
    {
        [$world, $transforms] = $this->world();
        $ids = [$this->addMesh($world, 0.0, -10.0), $this->addMesh($world, 3.0, -10.0), $this->addMesh($world, 6.0, -10.0)];
        $this->step($world, $transforms);
        $chunks = StaticChunks::forWorld($world);
        $chunks->define('first', $ids);
        $chunks->define('second', [$ids[2]]);

        self::assertSame([$ids[0], $ids[1]], $chunks->members('first'));
        self::assertSame([$ids[2]], $chunks->members('second'));
        self::assertCount(3, self::drawn($this->render($world)), 'each entity is drawn once');
    }

    public function testScreenSizeLodDropsAFarChunkOfTinyMembers(): void
    {
        MeshRegistry::register('speck', BoxMesh::generate(0.02, 0.02, 0.02));
        [$world, $transforms] = $this->world();
        $far = [$this->addMesh($world, 0.0, -400.0, 'speck'), $this->addMesh($world, 1.0, -401.0, 'speck')];
        $near = [$this->addMesh($world, 0.0, -10.0, 'speck'), $this->addMesh($world, 1.0, -11.0, 'speck')];
        $this->step($world, $transforms);
        $chunks = StaticChunks::forWorld($world);
        $chunks->define('far', $far);
        $chunks->define('near', $near);

        $drawn = self::drawn($this->render($world));

        self::assertSame(['speck|a|0.0,-10.0|-', 'speck|a|1.0,-11.0|-'], $drawn, 'the far chunk is below the screen-size ratio, the near one is inside the LOD near distance');
    }

    public function testGroupInstancingEmitsBoundedPackedBatches(): void
    {
        [$world, $transforms] = $this->world();
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->addMesh($world, $i * 2.0, -10.0, 'box', 'a', true);
        }
        $this->step($world, $transforms);
        StaticChunks::forWorld($world)->define('c', $ids, groupInstancing: true);

        $draws = self::draws($this->render($world));

        self::assertCount(1, $draws);
        self::assertInstanceOf(DrawMeshInstanced::class, $draws[0]);
        self::assertSame(5, $draws[0]->effectiveInstanceCount());
        self::assertNotNull($draws[0]->bounds);
        self::assertFalse($draws[0]->bounds->isUnbounded());
        self::assertSame(5 * 64, strlen($draws[0]->packedMatrices));
    }

    public function testPlanarMirrorSeesChunksBehindTheCamera(): void
    {
        [$world, $transforms] = $this->world();
        $ids = [$this->addMesh($world, 0.0, 20.0), $this->addMesh($world, 2.0, 22.0)];
        $this->step($world, $transforms);
        StaticChunks::forWorld($world)->define('behind', $ids);
        $list = new RenderCommandList();
        $list->add(new \PHPolygon\Rendering\Command\SetPlanarMirror(new Vec3(0.0, 0.0, -5.0), new Vec3(0.0, 0.0, 1.0), new Vec3(1.0, 0.0, 0.0), 10.0, 10.0));
        $commands = $this->render($world, $list, new Renderer3DSystem($this->spy, $list));

        $mirror = array_values(array_filter(self::draws($commands), static fn (object $c): bool => $c instanceof DrawMesh && $c->shadowOnly && !$c->castShadows));
        self::assertCount(2, $mirror);
    }

    public function testClearingTheWorldForgetsTheChunks(): void
    {
        [$world, $transforms] = $this->world();
        $ids = [$this->addMesh($world, 0.0, -10.0)];
        $this->step($world, $transforms);
        $chunks = StaticChunks::forWorld($world);
        $chunks->define('c', $ids);
        $system = new Renderer3DSystem(new NullRenderer3D(), new RenderCommandList());

        $system->onWorldClear($world);

        self::assertSame(0, $chunks->count());
        self::assertSame(0, $chunks->memberCount());
    }
}
