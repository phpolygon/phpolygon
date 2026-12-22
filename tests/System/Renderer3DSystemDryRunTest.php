<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\Camera3DComponent;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\Camera3DSystem;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\Transform3DSystem;

/**
 * Renderer3DSystem::beginDryRun()/finishDryRun(): the render phase builds the frame's commands without submitting
 * them, and a renderer that cannot warm itself gets nothing. (The Vio renderer's side: VioSceneWarmTest.)
 */
class Renderer3DSystemDryRunTest extends TestCase
{
    public function testADryRunNeverSubmitsAFrameAndTheNextNormalFrameIsThePlainPath(): void
    {
        $spy = new class extends NullRenderer3D {
            public int $renders = 0;

            public function render(RenderCommandList $commands): void
            {
                $this->renders++;
            }
        };
        $list = new RenderCommandList();
        $world = new World();
        $world->addSystem(new Transform3DSystem());
        $world->addSystem(new Camera3DSystem($list, 320, 200));
        $sys = new Renderer3DSystem($spy, $list);
        $world->addSystem($sys);
        $cam = $world->createEntity();
        $cam->attach(new Transform3D(position: new Vec3(0.0, 2.0, 5.0)));
        $cam->attach(new Camera3DComponent());
        $mesh = $world->createEntity();
        $mesh->attach(new Transform3D(position: new Vec3(0.0, 0.0, 0.0)));
        $mesh->attach(new MeshRenderer('box', 'm'));
        $world->update(0.0);

        $sys->beginDryRun();
        $world->render();
        self::assertNotSame([], $list->getCommands(), 'the dry run built the frame');
        self::assertFalse($sys->finishDryRun(), 'a renderer without warmScene() takes nothing');
        self::assertSame(0, $spy->renders, 'a dry run never submits a frame');
        self::assertSame([], $list->getCommands(), 'the list is empty again');

        $world->render();
        self::assertSame(1, $spy->renders);
        self::assertSame([], $list->getCommands());
    }
}
