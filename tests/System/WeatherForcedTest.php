<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\Weather;
use PHPolygon\Component\WeatherState;
use PHPolygon\ECS\World;
use PHPolygon\Rendering\Command\SetGroundWetness;
use PHPolygon\Rendering\Command\SetSnowCover;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\WeatherSystem;
use PHPUnit\Framework\TestCase;

/** Scripted weather: the game's values survive WeatherSystem and Renderer3DSystem, wall wetness is passed through. */
final class WeatherForcedTest extends TestCase
{
    private function worldWith(Weather $weather): World
    {
        $world = new World();
        $world->createEntity()->attach($weather);

        return $world;
    }

    private function spy(): NullRenderer3D
    {
        return new class extends NullRenderer3D {
            public ?SetGroundWetness $wet = null;
            public ?SetSnowCover $snow = null;

            public function render(RenderCommandList $commands): void
            {
                $wet = $commands->lastOfType(SetGroundWetness::class);
                $this->wet = $wet instanceof SetGroundWetness ? $wet : null;
                $snow = $commands->lastOfType(SetSnowCover::class);
                $this->snow = $snow instanceof SetSnowCover ? $snow : null;
            }
        };
    }

    public function testForcedWeatherKeepsTheGamesValuesThroughWeatherSystem(): void
    {
        $weather = new Weather(cloudCoverage: 0.1, humidity: 0.2, forced: true);
        $weather->rainIntensity = 0.8;
        $weather->snowIntensity = 0.4;
        $weather->fogDensity = 0.6;
        $weather->stormIntensity = 0.5;
        $weather->temperature = 11.0;
        $world = $this->worldWith($weather);
        $world->addSystem(new WeatherSystem());

        $world->update(5.0);

        // The physical model would fade the rain of a dry sky; forced leaves it.
        $this->assertSame(0.8, $weather->rainIntensity);
        $this->assertSame(0.4, $weather->snowIntensity);
        $this->assertSame(0.6, $weather->fogDensity);
        $this->assertSame(0.5, $weather->stormIntensity);
        $this->assertSame(0.1, $weather->cloudCoverage);
        $this->assertSame(0.2, $weather->humidity);
        $this->assertSame(11.0, $weather->temperature);
        // The bookkeeping still runs.
        $this->assertEqualsWithDelta(5.0, $weather->stateTimer, 1e-9);
        $this->assertSame(WeatherState::Storm, $weather->state);
    }

    public function testUnforcedWeatherStillEvolves(): void
    {
        $weather = new Weather(cloudCoverage: 0.0, humidity: 0.2);
        $weather->rainIntensity = 0.8;
        $world = $this->worldWith($weather);
        $world->addSystem(new WeatherSystem());

        $world->update(5.0);

        $this->assertLessThan(0.8, $weather->rainIntensity);
    }

    public function testForcedLightningFlashStillDecays(): void
    {
        $weather = new Weather(forced: true);
        $weather->lightningFlash = 1.0;
        $world = $this->worldWith($weather);
        $world->addSystem(new WeatherSystem());

        $world->update(0.1);

        $this->assertLessThan(1.0, $weather->lightningFlash);
    }

    public function testRenderer3DSystemDoesNotOverwriteForcedWetnessAndPassesWallWetness(): void
    {
        $weather = new Weather(forced: true, wallWetness: 0.6);
        $weather->groundWetness = 0.3;
        $weather->rainIntensity = 1.0; // would soak the ground to 1.0 in the physical model
        $weather->snowCover = 0.5;
        $world = $this->worldWith($weather);

        $spy = $this->spy();
        $system = new Renderer3DSystem($spy, new RenderCommandList());
        $system->update($world, 10.0);
        $system->render($world);

        $this->assertNotNull($spy->wet);
        $this->assertEqualsWithDelta(0.3, $spy->wet->rainWetness, 1e-9);
        $this->assertEqualsWithDelta(0.6, $spy->wet->wallWetness, 1e-9);
        $this->assertEqualsWithDelta(1.0, $spy->wet->raining, 1e-9);
        $this->assertEqualsWithDelta(0.3, $weather->groundWetness, 1e-9);
        $this->assertNotNull($spy->snow);
        $this->assertEqualsWithDelta(0.5, $spy->snow->cover, 1e-9);
    }

    public function testUnforcedRenderer3DSystemKeepsThePhysicalModel(): void
    {
        $weather = new Weather(wallWetness: 0.4);
        $weather->rainIntensity = 1.0;
        $world = $this->worldWith($weather);

        $spy = $this->spy();
        $system = new Renderer3DSystem($spy, new RenderCommandList());
        $system->update($world, 0.1);
        $system->render($world);

        $this->assertNotNull($spy->wet);
        $this->assertEqualsWithDelta(1.0, $spy->wet->rainWetness, 1e-9);
        $this->assertEqualsWithDelta(0.4, $spy->wet->wallWetness, 1e-9);
    }
}
