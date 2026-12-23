<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\Transform3DSystem;

/**
 * The safety net re-verifies 1/divisor of the resting set per tick; the
 * divisor is configurable, the default (32) is unchanged.
 */
class Transform3DSystemSafetyNetDivisorTest extends TestCase
{
    private function worldWith(Transform3DSystem $system, int $entities): World
    {
        $world = new World();
        $world->addSystem($system);
        for ($i = 0; $i < $entities; $i++) {
            $world->createEntity()->attach(new Transform3D(new Vec3((float) $i, 0.0, 0.0)));
        }
        $world->update(0.016); // everything processed once, now resting
        return $world;
    }

    public function testDefaultDivisorStaysThirtyTwo(): void
    {
        $system = new Transform3DSystem();
        $this->assertSame(32, $system->safetyNetDivisor());

        $world = $this->worldWith($system, 256);
        $world->update(0.016);
        $this->assertSame(8, $system->tickStats()['sampled']); // ceil(256 / 32)
    }

    public function testConstructorDivisorWidensTheSlice(): void
    {
        $system = new Transform3DSystem(128);
        $this->assertSame(128, $system->safetyNetDivisor());

        $world = $this->worldWith($system, 256);
        $world->update(0.016);
        $this->assertSame(2, $system->tickStats()['sampled']); // ceil(256 / 128)
    }

    public function testSetterChangesTheSliceFromTheNextTick(): void
    {
        $system = new Transform3DSystem();
        $world = $this->worldWith($system, 256);

        $system->setSafetyNetDivisor(128);
        $world->update(0.016);
        $this->assertSame(2, $system->tickStats()['sampled']);
    }

    public function testDivisorBelowOneIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Transform3DSystem(0);
    }

    public function testInPlaceWriteIsStillCaughtWithinTheConfiguredDivisor(): void
    {
        $system = new Transform3DSystem(128);
        $world = $this->worldWith($system, 128);
        $transforms = [];
        foreach ($world->componentPool(Transform3D::class) as $t) {
            $transforms[] = $t;
        }
        $transforms[5]->position->x = 500.0;

        for ($tick = 0; $tick < 128; $tick++) {
            $world->update(0.016);
        }
        $this->assertEqualsWithDelta(500.0, $transforms[5]->getWorldPosition()->x, 1e-5);
    }

    public function testCatchLogNamesTheConfiguredDivisor(): void
    {
        $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p3d-divisor-' . uniqid() . '.log';
        $previous = ini_set('error_log', $log);
        $env = getenv('PHPOLYGON_DEV_WARNINGS');
        putenv('PHPOLYGON_DEV_WARNINGS');
        try {
            $system = new Transform3DSystem(128);
            $world = $this->worldWith($system, 4);
            foreach ($world->componentPool(Transform3D::class) as $t) {
                $t->position->x = 99.0;
            }
            $world->update(0.016);
            $text = is_file($log) ? (string) file_get_contents($log) : '';
            $this->assertStringContainsString('up to 128 ticks late', $text);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            if ($env !== false) {
                putenv('PHPOLYGON_DEV_WARNINGS=' . $env);
            }
            @unlink($log);
        }
    }
}
