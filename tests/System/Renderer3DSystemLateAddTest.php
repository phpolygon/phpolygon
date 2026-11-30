<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Engine;
use PHPolygon\EngineConfig;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\Renderer3DSystem;

/** A render system added while the game runs takes the graphics settings the engine acts on. */
final class Renderer3DSystemLateAddTest extends TestCase
{
    public function testASystemAddedAfterStartupGetsTheLightBudget(): void
    {
        $file = sys_get_temp_dir() . '/phpolygon-late-system-' . bin2hex(random_bytes(6)) . '.json';
        try {
            $engine = new Engine(new EngineConfig(headless: true, graphicsSettingsPath: $file, firstLaunchCalibration: false));
            $engine->onInit(static function (Engine $e): void {
                $e->graphics->update(static fn (GraphicsSettings $s): GraphicsSettings => $s->with(pointLightBudget: 5));
            });
            $system = null;
            $engine->onUpdate(static function (Engine $e) use (&$system): void {
                $system = new Renderer3DSystem(new NullRenderer3D(), new RenderCommandList());
                $e->world->addSystem($system);
                $e->stop();
            });
            $engine->run();

            self::assertInstanceOf(Renderer3DSystem::class, $system);
            self::assertSame(5, (new \ReflectionProperty(Renderer3DSystem::class, 'pointLightBudget'))->getValue($system));
        } finally {
            @unlink($file);
        }
    }
}
