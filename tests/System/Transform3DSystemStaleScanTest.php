<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\Transform3DSystem;

/**
 * The set of dormant entities that were written to while asleep is looked at again only when something
 * woke up - not every tick (it holds one entry per such sleeper, tens of thousands in a streamed world).
 */
final class Transform3DSystemStaleScanTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('PHPOLYGON_DEV_WARNINGS=0');
    }

    protected function tearDown(): void
    {
        putenv('PHPOLYGON_DEV_WARNINGS');
    }

    /** @return array{World, Transform3DSystem, list<int>} */
    private function sleepingWorld(int $sleepers): array
    {
        $world = new World();
        $system = new Transform3DSystem();
        $ids = [];
        for ($i = 0; $i < $sleepers; $i++) {
            $ids[] = $world->createEntity()->attach(new Transform3D(new Vec3((float) $i, 0.0, 0.0)))->id;
        }
        $system->update($world, 0.016);
        $world->setEntitiesDormant($ids, true);
        foreach ($ids as $id) {
            $world->getComponent($id, Transform3D::class)->position = new Vec3(0.0, 5.0, 0.0);
        }
        $system->update($world, 0.016);

        return [$world, $system, $ids];
    }

    public function testTheStaleSetIsNotWalkedEveryTick(): void
    {
        [$world, $system] = $this->sleepingWorld(50);
        $system->update($world, 0.016); // the one scan that notices the sleepers are still asleep

        for ($i = 0; $i < 5; $i++) {
            $system->update($world, 0.016);
            self::assertSame(0, $system->tickStats()['staleScanned'], "tick {$i}: nothing woke, the stale set stays untouched");
        }
    }

    public function testAWakeScansTheStaleSetOnceAndRecomputesTheSleeper(): void
    {
        [$world, $system, $ids] = $this->sleepingWorld(50);
        $system->update($world, 0.016);

        $world->setEntityDormant($ids[7], false);
        $system->update($world, 0.016);

        self::assertSame(1, $system->tickStats()['stale']);
        self::assertEqualsWithDelta(5.0, $world->getComponent($ids[7], Transform3D::class)->worldMatrix->getTranslation()->y, 1.0e-9);

        $system->update($world, 0.016);
        $system->update($world, 0.016);
        self::assertSame(0, $system->tickStats()['staleScanned'], 'the set is quiet again after the wake was handled');
    }

    public function testASleeperThatWokeLongAfterTheLastScanStillCatchesUp(): void
    {
        [$world, $system, $ids] = $this->sleepingWorld(20);
        for ($i = 0; $i < 40; $i++) {
            $system->update($world, 0.016);
        }

        $world->setEntitiesDormant($ids, false);
        $system->update($world, 0.016);

        foreach ($ids as $id) {
            self::assertEqualsWithDelta(5.0, $world->getComponent($id, Transform3D::class)->worldMatrix->getTranslation()->y, 1.0e-9);
        }
    }
}
