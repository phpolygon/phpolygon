<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Engine;

use PHPolygon\Branding\StudioSplashInterface;
use PHPolygon\Engine;
use PHPolygon\EngineConfig;
use PHPolygon\Rendering\Renderer2DInterface;
use PHPolygon\Runtime\Warmup\Slice;
use PHPolygon\Runtime\Warmup\SlicedWarmupTask;
use PHPolygon\Runtime\Warmup\WarmupRunner;
use PHPUnit\Framework\TestCase;

/** Work of the game that runs while the splash screens are shown. */
final class EngineSplashWorkTest extends TestCase
{
    private int $pieces = 0;

    protected function tearDown(): void
    {
        putenv('PHPOLYGON_SPLASH_WORK');
    }

    private function task(int $pieces): SlicedWarmupTask
    {
        return new SlicedWarmupTask('build', function () use ($pieces): void {
            for ($i = 0; $i < $pieces; $i++) {
                $this->pieces++;
                Slice::point();
            }
        }, sliceSeconds: 0.0);
    }

    private function engine(float $budget = 0.0): Engine
    {
        return new Engine(new EngineConfig(headless: true, splashWorkBudget: $budget));
    }

    public function testEachStepDoesOneSliceAndTasksMayStillBeAddedLater(): void
    {
        $engine = $this->engine();
        $engine->splashWork()->add($this->task(3));

        $engine->stepSplashWork();
        $this->assertSame(1, $this->pieces);
        $engine->stepSplashWork();
        $this->assertSame(2, $this->pieces);
        $this->assertTrue($engine->splashWork()->finish('build'));
        $this->assertSame(3, $this->pieces);
    }

    public function testTheSwitchLeavesTheWorkToItsOwner(): void
    {
        putenv('PHPOLYGON_SPLASH_WORK=0');
        $engine = $this->engine();
        $engine->splashWork()->add($this->task(3));

        $engine->stepSplashWork();

        $this->assertSame(0, $this->pieces);
        $this->assertTrue($engine->splashWork()->finish('build'));
    }

    public function testTheStudioSplashStepsTheWorkWithEveryFrame(): void
    {
        $engine = $this->engine();
        $engine->splashWork()->add($this->task(1000));
        $splash = new class implements StudioSplashInterface {
            public int $frames = 0;

            public function render(Renderer2DInterface $renderer2D, float $elapsed): void
            {
                $this->frames++;
            }

            public function getDuration(): float
            {
                return 0.05;
            }

            public function isSkippable(float $elapsed): bool
            {
                return false;
            }
        };

        (new \ReflectionMethod(Engine::class, 'showStudioSplash'))->invoke($engine, $splash);

        $this->assertGreaterThan(0, $splash->frames);
        $this->assertSame(min(1000, $splash->frames), $this->pieces);
        $this->assertNotSame(WarmupRunner::PENDING, $engine->splashWork()->results()['build']['status']);
    }
}
