<?php

declare(strict_types=1);

namespace PHPolygon\Tests;

use PHPUnit\Framework\TestCase;
use PHPolygon\ECS\SystemInterface;
use PHPolygon\ECS\World;
use PHPolygon\Engine;
use PHPolygon\EngineConfig;

class EngineWarmFirstFrameTest extends TestCase
{
    public function testWithoutAVioRendererItDoesNothingAndRunsNoRenderPhase(): void
    {
        $engine = new Engine(new EngineConfig(headless: true));
        $spy = new class implements SystemInterface {
            public int $renders = 0;

            public function register(World $world): void
            {
            }

            public function unregister(World $world): void
            {
            }

            public function update(World $world, float $dt): void
            {
            }

            public function render(World $world): void
            {
                $this->renders++;
            }
        };
        $engine->world->addSystem($spy);

        self::assertFalse($engine->warmFirstFrame());
        self::assertSame(0, $spy->renders, 'no render system ran');
    }
}
