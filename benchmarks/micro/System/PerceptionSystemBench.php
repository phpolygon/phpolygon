<?php

declare(strict_types=1);

namespace PHPolygon\Benchmarks\Micro\System;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\Health;
use PHPolygon\Component\Perception;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\PerceptionSystem;
use PHPolygon\System\Physics3DSystem;

/**
 * One perception tick with 64 unaware watchers behind walls and four opponents:
 * the worst case, as nobody is alerted and every sight line is tested.
 *
 * Run: vendor/bin/phpbench run benchmarks/micro/System/PerceptionSystemBench.php --report=aggregate
 */
final class PerceptionSystemBench
{
    private World $world;
    private PerceptionSystem $perception;

    public function setUp(): void
    {
        // The Team enum lives in the Health component's file.
        class_exists(Health::class);
        $this->world = new World();
        $this->perception = new PerceptionSystem();
        $this->world->createEntity()
            ->attach(new Transform3D(new Vec3(0.0, 1.0, 0.0)))
            ->attach(new BoxCollider3D(size: new Vec3(200.0, 6.0, 1.0)));
        for ($i = 0; $i < 4; $i++) {
            $this->actor($i * 2.0, 10.0, Team::Player);
        }
        for ($i = 0; $i < 64; $i++) {
            $this->actor(($i % 16) * 2.0 - 16.0, -10.0 - intdiv($i, 16), Team::Enemy)
                ->attach(new Perception(sightRange: 60.0, proximityRange: 2.0));
        }
        (new Physics3DSystem())->update($this->world, 0.0);
    }

    /** @BeforeMethods("setUp") */
    public function benchUnawareTick(): void
    {
        $this->perception->update($this->world, 1.0 / 60.0);
    }

    private function actor(float $x, float $z, Team $team): \PHPolygon\ECS\Entity
    {
        $entity = $this->world->createEntity();
        $entity->attach(new Transform3D(new Vec3($x, 1.0, $z)))->attach(new Health(maxHp: 5, team: $team));

        return $entity;
    }
}
