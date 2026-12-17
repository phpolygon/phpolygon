<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\Wind;
use PHPolygon\ECS\World;
use PHPolygon\Rendering\Command\SetWaveAnimation;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\Renderer3DSystem;

/** The wave animation the system sends: formula by default, explicit values, inertia, one clock. */
class Renderer3DSystemWaveStateTest extends TestCase
{
    private WaveSpyRenderer3D $spy;

    private function system(): Renderer3DSystem
    {
        $this->spy = new WaveSpyRenderer3D();

        return new Renderer3DSystem($this->spy, new RenderCommandList());
    }

    private function frame(Renderer3DSystem $system, World $world, float $dt = 0.1): SetWaveAnimation
    {
        $system->update($world, $dt);
        $system->render($world);
        $wave = $this->spy->wave;
        self::assertInstanceOf(SetWaveAnimation::class, $wave);

        return $wave;
    }

    private function worldWithWind(float $intensity): World
    {
        $world = new World();
        $e = $world->createEntity();
        $world->attachComponent($e->id, $wind = new Wind());
        $wind->intensity = $intensity;

        return $world;
    }

    public function testTheFormulaAndTheTwoClocksAreTheDefault(): void
    {
        $system = $this->system();
        $world = $this->worldWithWind(1.0);
        $first = $this->frame($system, $world, 0.5);
        $second = $this->frame($system, $world, 0.5);

        self::assertEqualsWithDelta(0.1 + 0.25, $first->amplitude, 1e-9);
        self::assertEqualsWithDelta(0.4 + 0.15, $first->frequency, 1e-9);
        self::assertEqualsWithDelta(1.0, $second->phase, 1e-9, 'the system counts its own time as before');
    }

    public function testExplicitValuesReplaceTheFormula(): void
    {
        $system = $this->system();
        $system->setWaveState(0.05, null);
        $wave = $this->frame($system, $this->worldWithWind(1.0));

        self::assertEqualsWithDelta(0.05, $wave->amplitude, 1e-9);
        self::assertEqualsWithDelta(0.4 + 0.15, $wave->frequency, 1e-9, 'null keeps the formula for that value');
    }

    public function testInertiaSmoothsTheGusts(): void
    {
        $system = $this->system();
        $system->setWaveInertia(2.0);
        $world = $this->worldWithWind(0.0);
        $calm = $this->frame($system, $world)->amplitude;
        foreach ($world->query(Wind::class) as $entity) {
            $entity->get(Wind::class)->intensity = 2.0;
        }
        $after = $this->frame($system, $world)->amplitude;

        $target = 0.1 + 2.0 * 0.25;
        self::assertGreaterThan($calm, $after);
        self::assertLessThan($target, $after, 'one step does not reach the new target');
        self::assertEqualsWithDelta($calm + ($target - $calm) * (1.0 - exp(-0.1 / 2.0)), $after, 1e-9);
    }

    public function testOneClockMeansNoPhaseOfItsOwn(): void
    {
        $system = $this->system();
        $system->setWaveClockFollowsAnimation(true);
        $world = $this->worldWithWind(0.5);
        $this->frame($system, $world, 0.5);

        self::assertEqualsWithDelta(0.0, $this->frame($system, $world, 0.5)->phase, 1e-9, 'u_time alone drives the waves');
    }
}

/** Keeps the last SetWaveAnimation of the frame it was asked to render. */
final class WaveSpyRenderer3D extends NullRenderer3D
{
    public ?SetWaveAnimation $wave = null;

    public function render(RenderCommandList $commands): void
    {
        $found = $commands->ofType(SetWaveAnimation::class);
        $this->wave = $found !== [] ? $found[count($found) - 1] : null;
    }
}
