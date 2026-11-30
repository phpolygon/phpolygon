<?php

declare(strict_types=1);

namespace PHPolygon\Benchmarks\Micro\Rendering;

use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\StaticChunks;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\Transform3DSystem;

/**
 * The command-list build of 2000 static mesh entities (100 chunks of 20): every entity through
 * Renderer3DSystem's per-entity path against the same entities as StaticChunks (cached records,
 * one visibility entry per chunk). Headless, no GPU: the build is PHP only.
 *
 * Run:
 *   vendor/bin/phpbench run benchmarks/micro/Rendering/StaticChunksBench.php --report=aggregate
 */
final class StaticChunksBench
{
    private World $entityWorld;
    private World $chunkWorld;
    private Renderer3DSystem $entitySystem;
    private Renderer3DSystem $chunkSystem;
    private RenderCommandList $entityList;
    private RenderCommandList $chunkList;
    private SetCamera $camera;

    public function setUp(): void
    {
        MeshRegistry::register('bench_chunk_box', BoxMesh::generate(2.0, 3.0, 2.0));
        for ($m = 0; $m < 8; $m++) {
            MaterialRegistry::register("bench_chunk_mat_{$m}", new Material(albedo: new Color(0.2 + $m * 0.1, 0.5, 0.3)));
        }
        $eye = new Vec3(0.0, 30.0, -100.0);
        $this->camera = new SetCamera(
            Mat4::lookAt($eye, new Vec3(0.0, 0.0, 100.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(70.0), 16 / 9, 0.1, 600.0),
        );
        [$this->entityWorld, $this->entityList, $this->entitySystem] = $this->build(false);
        [$this->chunkWorld, $this->chunkList, $this->chunkSystem] = $this->build(true);
    }

    /** @return array{0: World, 1: RenderCommandList, 2: Renderer3DSystem} */
    private function build(bool $chunked): array
    {
        $world = new World();
        $transforms = new Transform3DSystem();
        $world->addSystem($transforms);
        $list = new RenderCommandList();
        $system = new Renderer3DSystem(new NullRenderer3D(), $list);
        mt_srand(5);
        $chunks = [];
        for ($c = 0; $c < 100; $c++) {
            $ox = ($c % 10) * 40.0 - 200.0;
            $oz = intdiv($c, 10) * 40.0;
            for ($i = 0; $i < 20; $i++) {
                $e = $world->createEntity();
                $world->attachComponent($e->id, new Transform3D(
                    new Vec3($ox + mt_rand(0, 3000) / 100, 0.0, $oz + mt_rand(0, 3000) / 100),
                    Quaternion::identity(),
                    new Vec3(1.0, 1.0, 1.0),
                ));
                $world->attachComponent($e->id, new MeshRenderer('bench_chunk_box', 'bench_chunk_mat_' . (($c + $i) % 8)));
                $chunks[$c][] = $e->id;
            }
        }
        $transforms->update($world, 0.016);
        if ($chunked) {
            $registry = StaticChunks::forWorld($world);
            foreach ($chunks as $c => $ids) {
                $registry->define("chunk{$c}", $ids);
            }
        }

        return [$world, $list, $system];
    }

    private function frame(World $world, RenderCommandList $list, Renderer3DSystem $system): void
    {
        $list->add($this->camera);
        $build = new \ReflectionMethod($system, 'renderCommands');
        $build->invoke($system, $world);
        $list->clear();
    }

    /**
     * @BeforeMethods("setUp")
     * @Revs(20)
     * @Iterations(5)
     */
    public function benchPerEntity(): void
    {
        $this->frame($this->entityWorld, $this->entityList, $this->entitySystem);
    }

    /**
     * @BeforeMethods("setUp")
     * @Revs(20)
     * @Iterations(5)
     */
    public function benchStaticChunks(): void
    {
        $this->frame($this->chunkWorld, $this->chunkList, $this->chunkSystem);
    }
}
