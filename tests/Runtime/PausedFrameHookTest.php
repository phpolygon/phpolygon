<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Runtime;

use PHPolygon\Engine;
use PHPolygon\EngineConfig;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** Engine::onPausedFrame: runs once per rendered frame while paused, never otherwise, and can resume. */
final class PausedFrameHookTest extends TestCase
{
    private function engine(): Engine
    {
        return new Engine(new EngineConfig(headless: true, skipSplash: true));
    }

    /** One rendered frame's dispatch (the frame loop calls it at the top of its render step). */
    private function frame(Engine $engine): void
    {
        (new ReflectionMethod($engine, 'dispatchPausedFrame'))->invoke($engine);
    }

    public function testHookRunsOnlyWhilePaused(): void
    {
        $engine = $this->engine();
        $calls = 0;
        $engine->onPausedFrame(static function () use (&$calls): void {
            $calls++;
        });

        $this->frame($engine);
        $this->assertSame(0, $calls, 'not paused: no call');

        $engine->pause();
        $this->frame($engine);
        $this->frame($engine);
        $this->assertSame(2, $calls);

        $engine->resume();
        $this->frame($engine);
        $this->assertSame(2, $calls, 'resumed: no call');
    }

    public function testHookCanResumeTheSimulation(): void
    {
        $engine = $this->engine();
        $engine->onPausedFrame(static function (Engine $e): void {
            $e->resume();
        });
        $engine->pause();

        $this->frame($engine);

        $this->assertFalse($engine->isPaused());
    }

    public function testDtIsZeroOnTheFirstFrameOfAPauseThenRealSeconds(): void
    {
        $engine = $this->engine();
        $dts = [];
        $engine->onPausedFrame(static function (Engine $e, float $dt) use (&$dts): void {
            $dts[] = $dt;
        });
        $engine->pause();
        $this->frame($engine);
        usleep(20_000);
        $this->frame($engine);
        $engine->resume();
        $this->frame($engine);
        $engine->pause();
        $this->frame($engine);

        $this->assertSame(0.0, $dts[0]);
        $this->assertGreaterThan(0.005, $dts[1]);
        $this->assertLessThan(1.0, $dts[1]);
        $this->assertSame(0.0, $dts[2], 'a new pause starts at 0 again');
    }
}
