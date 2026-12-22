<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\Camera3DComponent;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\Camera3DSystem;
use PHPolygon\System\Renderer3DSystem;

/**
 * A dry run of the render phase (Engine::warmFirstFrame()) must not use up what the first real frame still has to
 * report: the camera cut of a new scene, which temporal passes need to drop their history.
 */
class Camera3DSystemDryRunTest extends TestCase
{
    /** @return array{World, Camera3DSystem, Renderer3DSystem, object} */
    private static function scene(): array
    {
        $spy = new class extends NullRenderer3D {
            /** @var list<bool> */
            public array $cuts = [];

            public function render(RenderCommandList $commands): void
            {
                $this->cuts[] = $commands->lastOfType(SetCamera::class)?->cut ?? false;
            }
        };
        $list = new RenderCommandList();
        $world = new World();
        $camera = new Camera3DSystem($list, 320, 200);
        $world->addSystem($camera);
        $render = new Renderer3DSystem($spy, $list);
        $world->addSystem($render);
        $e = $world->createEntity();
        $e->attach(new Transform3D(position: new Vec3(0.0, 2.0, 5.0)));
        $e->attach(new Camera3DComponent());

        return [$world, $camera, $render, $spy];
    }

    public function testTheFirstRealFrameStillReportsTheCutAfterADryRun(): void
    {
        [$world, , , $plain] = self::scene();
        $world->render();
        $world->render();
        self::assertSame([true, false], $plain->cuts, 'the first frame of a camera is a cut, the next continues it');

        [$world, $camera, $render, $spy] = self::scene();
        $camera->beginDryRun();
        $render->beginDryRun();
        $world->render();
        $render->finishDryRun();
        $camera->endDryRun();
        self::assertSame([], $spy->cuts, 'the dry run submitted nothing');

        $world->render();
        $world->render();
        self::assertSame([true, false], $spy->cuts, 'after a dry run the first real frame is still the cut');
    }
}
