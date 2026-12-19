<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\Health;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\ShooterGameState;
use PHPolygon\Component\ShooterStatus;
use PHPolygon\Component\SquadMember;
use PHPolygon\Component\SquadOrder;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\Component\WeaponMode;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;
use PHPolygon\System\DamageSystem;
use PHPolygon\System\NavigationSystem;
use PHPolygon\System\Physics3DSystem;
use PHPolygon\System\SquadSystem;
use PHPolygon\System\WeaponSystem;
use PHPUnit\Framework\TestCase;

class SquadSystemTest extends TestCase
{
    private const DT = 1.0 / 60.0;

    public function testACombatantThatCostsNoLifeDiesWithoutEndingTheRun(): void
    {
        $world = new World();
        $state = new ShooterGameState(lives: 1);
        $health = new Health(maxHp: 5, team: Team::Player, despawnOnDeath: false, costsLife: false);

        DamageSystem::damage($world, 1, $health, 10.0, $state);

        $this->assertTrue($health->dead);
        $this->assertSame(1, $state->lives);
        $this->assertSame(ShooterStatus::Playing, $state->status);
    }

    public function testFollowersGatherBehindTheirLeader(): void
    {
        [$world, $leader, $member] = $this->squad(new Vec3(0.0, 0.0, 10.0));

        $this->advance($world, 300);

        $distance = sqrt($member->get(Transform3D::class)->position
            ->distanceSquaredTo($leader->get(Transform3D::class)->position));
        $this->assertLessThan(4.0, $distance);
        $this->assertGreaterThan(0.8, $distance);
    }

    public function testAMoveOrderSendsTheSquadThereAndHoldStopsIt(): void
    {
        [$world, $leader, $member] = $this->squad(new Vec3(0.0, 0.0, 2.0));
        SquadSystem::order($world, $leader->id, SquadOrder::Move, new Vec3(12.0, 0.0, 0.0));
        $this->advance($world, 400);
        $at = $member->get(Transform3D::class)->position;
        $this->assertLessThan(3.5, sqrt($at->distanceSquaredTo(new Vec3(12.0, 0.0, 0.0))));

        SquadSystem::order($world, $leader->id, SquadOrder::Follow);
        $this->advance($world, 30);
        SquadSystem::order($world, $leader->id, SquadOrder::Hold);
        $held = $member->get(Transform3D::class)->position;
        $this->advance($world, 120);
        $this->assertEqualsWithDelta(0.0, $held->distanceSquaredTo($member->get(Transform3D::class)->position), 0.01);
    }

    public function testFiresAtAVisibleOpponentOnlyWithWeaponsFree(): void
    {
        [$world, , $member] = $this->squad(new Vec3(0.0, 0.0, 2.0));
        $enemy = $this->enemy($world, new Vec3(0.0, 0.0, -10.0));

        $this->advance($world, 60);
        $this->assertSame(0, $member->get(Weapon::class)->shotsFired);

        $member->get(SquadMember::class)->weaponsFree = true;
        $this->advance($world, 60);
        $this->assertGreaterThan(0, $member->get(Weapon::class)->shotsFired);
        $this->assertLessThan(100, $enemy->get(Health::class)->hp);
    }

    public function testDoesNotShootThroughAWallAndTheDeadDoNothing(): void
    {
        [$world, $leader, $member] = $this->squad(new Vec3(0.0, 0.0, 2.0));
        $world->createEntity()->attach(new Transform3D(new Vec3(0.0, 1.0, -5.0)))
            ->attach(new BoxCollider3D(size: new Vec3(40.0, 4.0, 1.0)));
        (new Physics3DSystem())->update($world, 0.0);
        $this->enemy($world, new Vec3(0.0, 0.0, -10.0));
        $member->get(SquadMember::class)->weaponsFree = true;
        SquadSystem::order($world, $leader->id, SquadOrder::Hold);

        $this->advance($world, 60);
        $this->assertSame(0, $member->get(Weapon::class)->shotsFired);

        $member->get(Health::class)->dead = true;
        SquadSystem::order($world, $leader->id, SquadOrder::Move, new Vec3(10.0, 0.0, 10.0));
        $before = $member->get(Transform3D::class)->position;
        $this->advance($world, 60);
        $this->assertEqualsWithDelta(0.0, $before->distanceSquaredTo($member->get(Transform3D::class)->position), 1e-6);
    }

    public function testAccuracySpreadsMissesDeterministically(): void
    {
        $damage = function (float $accuracy): int {
            [$world, $leader, $member] = $this->squad(new Vec3(0.0, 0.0, 2.0));
            $enemy = $this->enemy($world, new Vec3(0.0, 0.0, -20.0));
            $member->get(SquadMember::class)->weaponsFree = true;
            $member->get(SquadMember::class)->accuracy = $accuracy;
            SquadSystem::order($world, $leader->id, SquadOrder::Hold);
            $this->advance($world, 600);

            return 100 - $enemy->get(Health::class)->hp;
        };

        $this->assertSame(0, $damage(0.0));
        $half = $damage(0.5);
        $this->assertSame($half, $damage(0.5));
        $this->assertGreaterThan(0, $half);
        $this->assertLessThan($damage(1.0), $half);
    }

    /** @return array{World, Entity, Entity} world, leader, member */
    private function squad(Vec3 $leaderAt): array
    {
        $world = new World();
        $world->addSystem(new SquadSystem(new NavGrid(-30.0, -30.0, 30.0, 30.0)));
        $world->addSystem(new NavigationSystem());
        $world->addSystem(new WeaponSystem());
        $world->addSystem(new DamageSystem());

        $leader = $world->createEntity();
        $leader->attach(new Transform3D($leaderAt))
            ->attach(new Health(maxHp: 100, team: Team::Player, despawnOnDeath: false));

        $member = $world->createEntity();
        $member->attach(new Transform3D(new Vec3(0.0, 0.0, 0.0)))
            ->attach(new NavMeshAgent(speed: 5.0, angularSpeed: 360.0, acceleration: 30.0, stoppingDistance: 0.3))
            ->attach(new CharacterController3D())
            ->attach(new Health(maxHp: 100, team: Team::Player, despawnOnDeath: false, costsLife: false))
            ->attach(new Weapon(mode: WeaponMode::Hitscan, fireRate: 10, damage: 1.0, muzzleOffset: new Vec3(0.0, 0.0, 0.0), requiresLineOfSight: true))
            ->attach(new SquadMember(leaderId: $leader->id, slot: 0));

        return [$world, $leader, $member];
    }

    private function enemy(World $world, Vec3 $at): Entity
    {
        $enemy = $world->createEntity();
        $enemy->attach(new Transform3D($at))->attach(new Health(maxHp: 100, team: Team::Enemy));

        return $enemy;
    }

    private function advance(World $world, int $ticks): void
    {
        for ($i = 0; $i < $ticks; $i++) {
            $world->update(self::DT);
        }
    }
}
