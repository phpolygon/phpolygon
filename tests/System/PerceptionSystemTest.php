<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\Health;
use PHPolygon\Component\Perception;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\PerceptionSystem;
use PHPolygon\System\Physics3DSystem;
use PHPUnit\Framework\TestCase;

class PerceptionSystemTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // The Team enum lives in the Health component's file.
        class_exists(Health::class);
    }

    public function testSeesAnOpponentInViewButNotBehindAWallOrTooFar(): void
    {
        $world = $this->world();
        $this->actor($world, 0.0, Team::Player);
        $near = $this->watcher($world, -20.0);
        $far = $this->watcher($world, -40.0);
        $hidden = $this->watcher($world, 20.0);
        $world->createEntity()
            ->attach(new Transform3D(new Vec3(0.0, 1.0, 10.0)))
            ->attach(new BoxCollider3D(size: new Vec3(20.0, 6.0, 1.0)));

        $this->tick($world);

        $this->assertTrue($near->alerted);
        $this->assertFalse($far->alerted);
        $this->assertFalse($hidden->alerted);
    }

    public function testProximityAndDamageAlertWithoutSight(): void
    {
        $world = $this->world();
        $this->actor($world, 0.0, Team::Player);
        $close = $this->watcher($world, -5.0, new Perception(sightRange: 0.0, proximityRange: 8.0));
        $hurt = $this->watcher($world, -50.0);
        $unhurt = $this->watcher($world, -70.0);
        foreach ($world->query(Perception::class, Health::class) as $entity) {
            if ($entity->get(Perception::class) === $hurt) {
                $entity->get(Health::class)->hp--;
            }
        }

        $this->tick($world);

        $this->assertTrue($close->alerted);
        $this->assertTrue($hurt->alerted);
        $this->assertFalse($unhurt->alerted);
    }

    public function testShotsAreHeardOnceWithinTheirRadius(): void
    {
        $world = $this->world();
        $weapon = new Weapon(noiseRadius: 50.0);
        $this->actor($world, 0.0, Team::Player)->attach($weapon);
        $inside = $this->watcher($world, -45.0, new Perception(sightRange: 0.0, proximityRange: 0.0, callRadius: 0.0));
        $outside = $this->watcher($world, -55.0, new Perception(sightRange: 0.0, proximityRange: 0.0));

        $this->tick($world);
        $this->assertFalse($inside->alerted, 'silent until a shot');

        $weapon->shotsFired = 1;
        $this->tick($world);
        $this->assertTrue($inside->alerted);
        $this->assertFalse($outside->alerted);
        $this->assertSame(1, $weapon->shotsHeard);
    }

    public function testACallReachesNearbyAlliesButIsNotPassedOn(): void
    {
        $world = $this->world();
        $this->actor($world, 0.0, Team::Player);
        $blind = static fn(): Perception => new Perception(sightRange: 0.0, proximityRange: 0.0, callRadius: 10.0);
        $spotter = $this->watcher($world, -5.0, new Perception(sightRange: 0.0, proximityRange: 8.0, callRadius: 10.0));
        $neighbour = $this->watcher($world, -14.0, $blind());
        $beyond = $this->watcher($world, -22.0, $blind());

        for ($i = 0; $i < 5; $i++) {
            $this->tick($world);
        }

        $this->assertTrue($spotter->alerted);
        $this->assertTrue($neighbour->alerted);
        $this->assertFalse($beyond->alerted);
    }

    private function world(): World
    {
        $world = new World();
        $world->addSystem(new Physics3DSystem());
        $world->addSystem(new PerceptionSystem());
        return $world;
    }

    private function tick(World $world): void
    {
        $world->update(1.0 / 60.0);
    }

    private function actor(World $world, float $z, Team $team): \PHPolygon\ECS\Entity
    {
        $entity = $world->createEntity();
        $entity->attach(new Transform3D(new Vec3(0.0, 1.0, $z)))->attach(new Health(maxHp: 5, team: $team));
        return $entity;
    }

    private function watcher(World $world, float $z, ?Perception $perception = null): Perception
    {
        $perception ??= new Perception(sightRange: 25.0, proximityRange: 0.0, callRadius: 0.0);
        $this->actor($world, $z, Team::Enemy)->attach($perception);
        return $perception;
    }
}
