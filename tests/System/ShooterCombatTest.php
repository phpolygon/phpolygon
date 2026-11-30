<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\Health;
use PHPolygon\Component\MeleeAttack;
use PHPolygon\Component\Projectile;
use PHPolygon\Component\ShooterController;
use PHPolygon\Component\ShooterGameState;
use PHPolygon\Component\ShooterIntent;
use PHPolygon\Component\ShooterMovement;
use PHPolygon\Component\ShooterStatus;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\Component\WeaponMode;
use PHPolygon\Component\WeaponReliability;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\DamageSystem;
use PHPolygon\System\MeleeSystem;
use PHPolygon\System\Physics3DSystem;
use PHPolygon\System\ProjectileSystem;
use PHPolygon\System\ShooterControllerSystem;
use PHPolygon\System\WeaponSystem;
use PHPUnit\Framework\TestCase;

class ShooterCombatTest extends TestCase
{
    private const DT = 1.0 / 60.0;

    public function testIntentMovesAimsAndFiresWithoutAnyInputDevice(): void
    {
        $world = new World();
        $world->addSystem(new ShooterControllerSystem());
        $player = $world->createEntity();
        $player->attach(new Transform3D(new Vec3(0.0, 0.0, 0.0)))
            ->attach(new ShooterController(ShooterMovement::FirstPerson, moveSpeed: 0.1))
            ->attach(new Weapon())
            ->attach(new ShooterIntent(moveForward: 1.0, yaw: M_PI / 2, fire: true));

        $world->update(self::DT);

        // Yaw 90 degrees turns the -Z forward direction to -X.
        $position = $player->get(Transform3D::class)->position;
        $this->assertEqualsWithDelta(-0.1, $position->x, 1e-9);
        $this->assertEqualsWithDelta(0.0, $position->z, 1e-9);
        $this->assertEqualsWithDelta(-1.0, $player->get(Weapon::class)->aim->x, 1e-9);
        $this->assertTrue($player->get(Weapon::class)->firing);
    }

    public function testIntentIsNotFasterDiagonallyAndKeepsPartialSpeed(): void
    {
        $world = new World();
        $world->addSystem(new ShooterControllerSystem());
        $player = $world->createEntity();
        $intent = new ShooterIntent(moveRight: 1.0, moveForward: 1.0);
        $player->attach(new Transform3D(new Vec3(0.0, 0.0, 0.0)))
            ->attach(new ShooterController(ShooterMovement::FirstPerson, moveSpeed: 0.1))
            ->attach($intent);

        $world->update(self::DT);
        $this->assertEqualsWithDelta(0.1, $player->get(Transform3D::class)->position->length(), 1e-9);

        $player->get(Transform3D::class)->position = new Vec3(0.0, 0.0, 0.0);
        $intent->moveRight = 0.0;
        $intent->moveForward = 0.5;
        $world->update(self::DT);
        $this->assertEqualsWithDelta(0.05, $player->get(Transform3D::class)->position->length(), 1e-9);
    }

    public function testHitscanWithLineOfSightStopsAtAWall(): void
    {
        foreach ([false => true, true => false] as $requires => $hits) {
            $world = $this->world(new Physics3DSystem(), new WeaponSystem());
            $this->wall($world, -5.0);
            $this->gunner($world, new Weapon(mode: WeaponMode::Hitscan, damage: 1.0, autoFire: true, requiresLineOfSight: (bool) $requires));
            $target = $this->target($world, -10.0);

            $world->update(self::DT);

            $this->assertSame($hits ? 2 : 3, $target->get(Health::class)->hp, "requiresLineOfSight=$requires");
        }
    }

    public function testHitscanWithLineOfSightHitsInTheOpen(): void
    {
        $world = $this->world(new Physics3DSystem(), new WeaponSystem());
        $gunner = $this->gunner($world, new Weapon(mode: WeaponMode::Hitscan, autoFire: true, requiresLineOfSight: true));
        $target = $this->target($world, -10.0);

        $world->update(self::DT);

        $this->assertSame(2, $target->get(Health::class)->hp);
        $this->assertSame(1, $gunner->get(Weapon::class)->shotsFired);
        $this->assertEqualsWithDelta(-10.0, $gunner->get(Weapon::class)->lastShotEnd?->z ?? 0.0, 1e-9);
    }

    public function testProjectileEndsAtAWall(): void
    {
        $world = $this->world(new Physics3DSystem(), new WeaponSystem(), new ProjectileSystem(), new DamageSystem());
        $this->wall($world, -5.0);
        $this->gunner($world, new Weapon(fireRate: 600, projectileSpeed: 1.0, muzzleOffset: new Vec3(0.0, 0.0, 0.0), autoFire: true, requiresLineOfSight: true));
        $target = $this->target($world, -10.0);

        for ($i = 0; $i < 30; $i++) {
            $world->update(self::DT);
        }

        $this->assertSame(3, $target->get(Health::class)->hp);
        $this->assertSame(0, iterator_count($this->ids($world, Projectile::class)));
    }

    public function testMaintainedWeaponNeverFailsHoweverHot(): void
    {
        $reliability = new WeaponReliability(condition: 700, reliableFrom: 700, worstChance: WeaponReliability::CHANCE_SCALE, heatPerShot: 1000, coolingPerTick: 0);
        for ($i = 0; $i < 500; $i++) {
            $this->assertTrue($reliability->tryShot());
        }
        $this->assertSame(0, $reliability->failures);
    }

    public function testFailureChanceRisesWithWearAndHeat(): void
    {
        $reliability = new WeaponReliability(condition: 350, reliableFrom: 700, worstChance: 200_000, heatPenaltyPercent: 100);
        $this->assertSame(100_000, $reliability->failureChance());
        $reliability->heat = $reliability->maxHeat;
        $this->assertSame(200_000, $reliability->failureChance());
        $reliability->heat = 0;
        $reliability->condition = 0;
        $this->assertSame(200_000, $reliability->failureChance());
    }

    public function testFailuresAreReproducibleFromTheSeed(): void
    {
        $run = static function (int $seed): string {
            $reliability = new WeaponReliability(condition: 0, worstChance: 300_000, autoClear: true, clearTicks: 1, seed: $seed);
            $shots = '';
            for ($i = 0; $i < 100; $i++) {
                $reliability->tick();
                $shots .= $reliability->tryShot() ? '1' : '0';
            }
            return $shots;
        };

        $this->assertSame($run(5), $run(5));
        $this->assertNotSame($run(5), $run(6));
        $this->assertStringContainsString('0', $run(5));
        $this->assertStringContainsString('1', $run(5));
    }

    public function testJammedWeaponFiresAgainOnlyAfterBeingCleared(): void
    {
        $world = $this->world(new WeaponSystem());
        $reliability = new WeaponReliability(condition: 0, worstChance: WeaponReliability::CHANCE_SCALE, clearTicks: 3);
        $gunner = $this->gunner($world, new Weapon(mode: WeaponMode::Hitscan, fireRate: 1, autoFire: true));
        $gunner->attach($reliability);

        for ($i = 0; $i < 20; $i++) {
            $world->update(self::DT);
        }
        $this->assertTrue($reliability->jammed, 'stays jammed without a clearing request');
        $this->assertSame(1, $reliability->failures);
        $this->assertSame(0, $gunner->get(Weapon::class)->shotsFired);

        $reliability->condition = 1000;
        $reliability->clearRequested = true;
        for ($i = 0; $i < 3; $i++) {
            $world->update(self::DT);
            $this->assertTrue($reliability->jammed);
        }
        $world->update(self::DT);
        $this->assertFalse($reliability->jammed);
        $this->assertSame(1, $gunner->get(Weapon::class)->shotsFired);
    }

    public function testMeleeHitsAfterTheWindUpAndCanBeDodged(): void
    {
        $world = $this->world(new MeleeSystem());
        $world->createEntity()
            ->attach(new Transform3D(new Vec3(0.0, 0.0, 0.0)))
            ->attach(new Health(maxHp: 3, team: Team::Enemy))
            ->attach(new MeleeAttack(range: 1.5, damage: 1.0, windup: 3, cooldown: 2));
        $player = $this->target($world, -1.0, Team::Player);

        for ($i = 0; $i < 3; $i++) {
            $world->update(self::DT);
        }
        $this->assertSame(3, $player->get(Health::class)->hp, 'still winding up');
        $world->update(self::DT);
        $this->assertSame(2, $player->get(Health::class)->hp);

        // Two ticks of recovery, then a new wind-up that the player walks out of.
        for ($i = 0; $i < 3; $i++) {
            $world->update(self::DT);
        }
        $player->get(Transform3D::class)->position = new Vec3(0.0, 0.0, -4.0);
        for ($i = 0; $i < 10; $i++) {
            $world->update(self::DT);
        }
        $this->assertSame(2, $player->get(Health::class)->hp);
    }

    public function testMeleeDoesNotReachThroughAWallAndStopsWhenTheRunIsLost(): void
    {
        $world = $this->world(new Physics3DSystem(), new MeleeSystem());
        $this->wall($world, -0.5, 0.1);
        $state = new ShooterGameState(lives: 1);
        $world->createEntity()->attach($state);
        $world->createEntity()
            ->attach(new Transform3D(new Vec3(0.0, 0.0, 0.0)))
            ->attach(new Health(team: Team::Enemy))
            ->attach(new MeleeAttack(range: 1.5, damage: 9.0, windup: 1));
        $player = $this->target($world, -1.0, Team::Player);

        for ($i = 0; $i < 10; $i++) {
            $world->update(self::DT);
        }
        $this->assertSame(3, $player->get(Health::class)->hp);

        $state->status = ShooterStatus::Lost;
        $player->get(Transform3D::class)->position = new Vec3(0.0, 0.0, 1.0);
        for ($i = 0; $i < 10; $i++) {
            $world->update(self::DT);
        }
        $this->assertSame(3, $player->get(Health::class)->hp);
    }

    public function testIntentDrivenPlayerStopsAtAWall(): void
    {
        $world = $this->world(new ShooterControllerSystem(), new Physics3DSystem());
        $this->wall($world, -5.0);
        $player = $world->createEntity();
        $player->attach(new Transform3D(new Vec3(0.0, 0.9, 0.0)))
            ->attach(new ShooterController(ShooterMovement::FirstPerson, moveSpeed: 0.1))
            ->attach(new CharacterController3D())
            ->attach(new ShooterIntent(moveForward: 1.0));

        for ($i = 0; $i < 120; $i++) {
            $world->update(self::DT);
        }

        $this->assertGreaterThan(-5.0, $player->get(Transform3D::class)->position->z);
    }

    private function world(\PHPolygon\ECS\SystemInterface ...$systems): World
    {
        $world = new World();
        foreach ($systems as $system) {
            $world->addSystem($system);
        }
        return $world;
    }

    private function wall(World $world, float $z, float $depth = 0.2): void
    {
        $world->createEntity()
            ->attach(new Transform3D(new Vec3(0.0, 1.0, $z)))
            ->attach(new BoxCollider3D(size: new Vec3(10.0, 4.0, $depth)));
    }

    private function gunner(World $world, Weapon $weapon): Entity
    {
        $entity = $world->createEntity();
        $entity->attach(new Transform3D(new Vec3(0.0, 0.0, 0.0)))
            ->attach(new Health(maxHp: 5, team: Team::Player))
            ->attach($weapon);
        return $entity;
    }

    private function target(World $world, float $z, Team $team = Team::Enemy): Entity
    {
        $entity = $world->createEntity();
        $entity->attach(new Transform3D(new Vec3(0.0, 0.0, $z)))
            ->attach(new Health(maxHp: 3, team: $team, contactRadius: 0.5));
        return $entity;
    }

    /**
     * @param class-string<\PHPolygon\ECS\ComponentInterface> $component
     * @return \Generator<int>
     */
    private function ids(World $world, string $component): \Generator
    {
        foreach ($world->query($component) as $entity) {
            yield $entity->id;
        }
    }
}
