<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\Transform3DSystem;

/**
 * Sleepers leave the safety net's sample and rejoin, checked, when they wake.
 */
final class Transform3DSystemDormantSamplingTest extends TestCase
{
    private World $world;

    /** @var list<int> */
    private array $ids = [];

    protected function setUp(): void
    {
        putenv('PHPOLYGON_PERF_DORMANT_SAMPLING');
        putenv('PHPOLYGON_DEV_WARNINGS=0');
        $this->world = new World();
        $this->ids = [];
        for ($i = 0; $i < 100; $i++) {
            $this->ids[] = $this->world->createEntity()->attach(new Transform3D(new Vec3((float) $i, 0.0, 0.0)))->id;
        }
    }

    protected function tearDown(): void
    {
        putenv('PHPOLYGON_PERF_DORMANT_SAMPLING');
        putenv('PHPOLYGON_DEV_WARNINGS');
    }

    private function tick(Transform3DSystem $system, int $ticks = 1): void
    {
        for ($i = 0; $i < $ticks; $i++) {
            $system->update($this->world, 1.0 / 60.0);
        }
    }

    private function transform(int $id): Transform3D
    {
        return $this->world->getComponent($id, Transform3D::class);
    }

    public function testSleepersLeaveTheSampleAndComeBack(): void
    {
        $system = new Transform3DSystem();
        $this->tick($system);
        $sleepers = array_slice($this->ids, 0, 70);
        $this->world->setEntitiesDormant($sleepers, true);
        $this->tick($system, 64);

        self::assertSame(['resting' => 30, 'parked' => 70], $system->safetyNetStats());

        $this->world->setEntitiesDormant($sleepers, false);
        $this->tick($system, 9);

        self::assertSame(['resting' => 100, 'parked' => 0], $system->safetyNetStats());
    }

    public function testInPlaceWriteWhileDormantIsCaughtOnWake(): void
    {
        $system = new Transform3DSystem();
        $this->tick($system);
        $id = $this->ids[5];
        $this->world->setEntityDormant($id, true);
        $this->tick($system, 40);
        $this->transform($id)->position->y = 7.0;

        $this->world->setEntityDormant($id, false);
        $this->tick($system);

        self::assertEqualsWithDelta(7.0, $this->transform($id)->worldMatrix->getTranslation()->y, 1.0e-9);
    }

    public function testInPlaceWriteAfterWakeIsStillCaught(): void
    {
        $system = new Transform3DSystem();
        $this->tick($system);
        $id = $this->ids[5];
        $this->world->setEntityDormant($id, true);
        $this->tick($system, 40);
        $this->world->setEntityDormant($id, false);
        $this->tick($system, 9);

        $this->transform($id)->position->y = 3.0;
        $this->tick($system, 33);

        self::assertEqualsWithDelta(3.0, $this->transform($id)->worldMatrix->getTranslation()->y, 1.0e-9);
    }

    public function testDestroyedSleeperLeavesNothingBehind(): void
    {
        $system = new Transform3DSystem();
        $this->tick($system);
        $id = $this->ids[5];
        $this->world->setEntityDormant($id, true);
        $this->tick($system, 40);

        $this->world->destroyEntity($id);
        $this->tick($system);

        self::assertSame(['resting' => 99, 'parked' => 0], $system->safetyNetStats());
    }

    public function testSwitchKeepsSleepersInTheSample(): void
    {
        putenv('PHPOLYGON_PERF_DORMANT_SAMPLING=0');
        $system = new Transform3DSystem();
        $this->tick($system);
        $this->world->setEntitiesDormant(array_slice($this->ids, 0, 70), true);
        $this->tick($system, 64);

        self::assertSame(['resting' => 100, 'parked' => 0], $system->safetyNetStats());
    }
}
