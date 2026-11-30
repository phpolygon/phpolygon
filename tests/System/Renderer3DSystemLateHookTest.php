<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\Weather;
use PHPolygon\ECS\World;
use PHPolygon\Engine;
use PHPolygon\EngineConfig;
use PHPolygon\Rendering\Command\SetGroundWetness;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\Renderer3DSystem;
use PHPUnit\Framework\TestCase;

/** Late hooks of the render command list: they run after the engine's commands, in order, and their commands come last. */
final class Renderer3DSystemLateHookTest extends TestCase
{
    /** @return array{0: Renderer3DSystem, 1: RenderCommandList, 2: object} */
    private function rig(): array
    {
        $spy = new class extends NullRenderer3D {
            /** @var list<object> */
            public array $seen = [];

            public function render(RenderCommandList $commands): void
            {
                $this->seen = $commands->getCommands();
            }
        };
        $list = new RenderCommandList();

        return [new Renderer3DSystem($spy, $list), $list, $spy];
    }

    public function testLateHookCommandComesAfterTheEnginesOwnAndWins(): void
    {
        [$system, $list, $spy] = $this->rig();
        $world = new World();
        $world->createEntity()->attach(new Weather());
        $list->addLateHook(static function (RenderCommandList $cmds, World $w): void {
            $engine = $cmds->lastOfType(SetGroundWetness::class);
            self::assertInstanceOf(SetGroundWetness::class, $engine, 'the hook sees the engine\'s command');
            $cmds->add(new SetGroundWetness(0.77, 0.0, null, 0.5));
        });

        $system->render($world);

        $all = array_values(array_filter($spy->seen, static fn(object $c): bool => $c instanceof SetGroundWetness));
        $this->assertCount(2, $all);
        $this->assertEqualsWithDelta(0.77, $all[1]->rainWetness, 1e-9, 'the last SetGroundWetness is the hook\'s');
        $this->assertSame(0.0, $all[0]->rainWetness);
    }

    public function testHooksRunInOrderThenRegistrationOrder(): void
    {
        $list = new RenderCommandList();
        $log = [];
        $list->addLateHook(static function () use (&$log): void { $log[] = 'b1'; }, 5);
        $list->addLateHook(static function () use (&$log): void { $log[] = 'a'; }, -1);
        $list->addLateHook(static function () use (&$log): void { $log[] = 'b2'; }, 5);

        $list->runLateHooks(new World());

        $this->assertSame(['a', 'b1', 'b2'], $log);
    }

    public function testRemovedHookNoLongerRuns(): void
    {
        $list = new RenderCommandList();
        $runs = 0;
        $id = $list->addLateHook(static function () use (&$runs): void { $runs++; });
        $list->runLateHooks(new World());
        $list->removeLateHook($id);
        $list->runLateHooks(new World());

        $this->assertSame(1, $runs);
    }

    public function testHooksRunEveryFrameAndSurviveTheListClear(): void
    {
        [$system, $list] = $this->rig();
        $runs = 0;
        $list->addLateHook(static function () use (&$runs): void { $runs++; });

        $world = new World();
        $system->render($world);
        $system->render($world);

        $this->assertSame(2, $runs);
    }

    public function testEngineRegistersOnItsCommandList(): void
    {
        $engine = new Engine(new EngineConfig(headless: true, skipSplash: true, is3D: true));
        $id = $engine->onLateRenderCommands(static function (): void {});
        $this->assertGreaterThanOrEqual(0, $id);

        $flat = new Engine(new EngineConfig(headless: true, skipSplash: true));
        $this->assertSame(-1, $flat->onLateRenderCommands(static function (): void {}));
    }
}
