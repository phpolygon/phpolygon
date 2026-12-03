<?php

declare(strict_types=1);

namespace PHPolygon\Benchmarks\Micro\System;

use PHPolygon\Animation\Pose;
use PHPolygon\Animation\PoseClip;
use PHPolygon\Animation\PoseLibrary;
use PHPolygon\Animation\PoseRig;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\SkinnedMeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\PosePlayerSystem;
use PHPolygon\System\SkinnedMeshRendererSystem;
use PHPolygon\System\Transform3DSystem;

/**
 * CPU cost of one frame of SkinnedMeshRendererSystem for 16 figures of 100 parts on 33
 * joints with two LOD steps (command building only, no GPU): standing still (cached
 * palettes) and every figure in a new pose each frame (PosePlayerSystem included).
 *
 * Run:
 *   vendor/bin/phpbench run benchmarks/micro/System/SkinnedMeshRendererBench.php --report=aggregate
 */
final class SkinnedMeshRendererBench
{
    private World $world;
    private PosePlayerSystem $poses;
    private SkinnedMeshRendererSystem $system;
    private RenderCommandList $list;
    private SetCamera $camera;

    public function setUp(): void
    {
        PoseLibrary::clear();
        SkinnedMeshRegistry::clear();
        $rig = (new PoseRig())->joint('j0', null, new Vec3(0.0, 0.9, 0.0));
        for ($j = 1; $j < 33; $j++) {
            $rig->joint("j{$j}", 'j' . intdiv($j - 1, 2), new Vec3(0.05, 0.05, 0.0));
        }
        PoseLibrary::registerRig('dense', $rig);
        PoseLibrary::registerClip('move', PoseClip::procedural(2.0, true, static fn (float $t): Pose => Pose::degrees(['j1' => [20.0 * sin($t * M_PI)], 'j5' => [0.0, 0.0, 10.0 * $t]])));
        $box = BoxMesh::generate(0.1, 0.1, 0.1);
        $skin = SkinnedMeshData::fromInfluences($box, array_fill(0, $box->vertexCount(), ['j1' => 1.0]), $rig);
        for ($i = 0; $i < 100; $i++) {
            foreach (['', '_l1', '_l2'] as $level) {
                SkinnedMeshRegistry::register("p{$i}{$level}", $skin);
            }
            SkinnedMeshRegistry::registerLods("p{$i}", [[8.0, "p{$i}_l1"], [18.0, "p{$i}_l2"]]);
        }

        $this->world = new World();
        $this->list = new RenderCommandList();
        $this->poses = new PosePlayerSystem();
        $this->world->addSystem($this->poses);
        $this->world->addSystem(new Transform3DSystem());
        $this->system = new SkinnedMeshRendererSystem($this->list);
        for ($f = 0; $f < 16; $f++) {
            $e = $this->world->createEntity();
            $e->attach(new Transform3D(position: new Vec3((($f % 4) - 1.5) * 1.6, 0.0, -4.0 - intdiv($f, 4) * 8.0)));
            $figure = new SkinnedMeshRenderer();
            for ($i = 0; $i < 100; $i++) {
                $figure->addPart("p{$i}", 'm' . ($i % 6));
            }
            $e->attach($figure);
            $player = new PosePlayer('dense', [], 'move');
            $player->time = $f * 0.113;
            $e->attach($player);
        }
        $this->world->update(1.0 / 60.0);
        $this->camera = new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 2.0, 1.0), new Vec3(0.0, 0.8, -12.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 16.0 / 9.0, 0.1, 200.0),
        );
    }

    /**
     * @BeforeMethods("setUp")
     * @Revs(100)
     * @Iterations(5)
     */
    public function benchStandingStill(): void
    {
        $this->frame();
    }

    /**
     * @BeforeMethods("setUp")
     * @Revs(100)
     * @Iterations(5)
     */
    public function benchAllMoving(): void
    {
        $this->poses->update($this->world, 1.0 / 60.0);
        $this->frame();
    }

    private function frame(): void
    {
        $this->list->clear();
        $this->list->add($this->camera);
        $this->system->render($this->world);
    }
}
