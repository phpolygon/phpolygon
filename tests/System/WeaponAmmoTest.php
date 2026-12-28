<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\Health;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\ShooterController;
use PHPolygon\Component\ShooterIntent;
use PHPolygon\Component\ShooterMovement;
use PHPolygon\Component\SquadMember;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\Component\WeaponMagazine;
use PHPolygon\Component\WeaponMode;
use PHPolygon\Component\WeaponReliability;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;
use PHPolygon\System\ShooterControllerSystem;
use PHPolygon\System\SquadSystem;
use PHPolygon\System\WeaponSystem;

class WeaponAmmoTest extends TestCase
{
    public function testAShotTakesOneRoundHoweverManyPelletsItHas(): void
    {
        [$world, , $weapon, $magazine] = $this->shooter(new WeaponMagazine(capacity: 3), pellets: 6);

        $this->pull($world, $weapon);

        self::assertSame(1, $weapon->shotsFired);
        self::assertSame(2, $magazine->rounds);
    }

    public function testAnEmptyMagazineDoesNotShoot(): void
    {
        [$world, , $weapon, $magazine] = $this->shooter(new WeaponMagazine(capacity: 2, autoReload: false));

        for ($i = 0; $i < 5; $i++) {
            $this->pull($world, $weapon);
        }

        self::assertSame(2, $weapon->shotsFired);
        self::assertSame(0, $magazine->rounds);
        self::assertSame(3, $magazine->dryPulls);
        self::assertFalse($magazine->isReloading());
    }

    public function testPullingTheTriggerOnAnEmptyMagazineReloads(): void
    {
        [$world, , $weapon, $magazine] = $this->shooter(new WeaponMagazine(capacity: 1, reserve: 5, reloadTicks: 3));

        $this->pull($world, $weapon);
        self::assertFalse($magazine->isReloading(), 'the last shot alone does not reload');

        $this->pull($world, $weapon);
        self::assertTrue($magazine->isReloading());
        self::assertSame(1, $weapon->shotsFired);

        $this->pull($world, $weapon);
        $this->pull($world, $weapon);
        self::assertSame(1, $weapon->shotsFired, 'no shot while reloading');

        $this->pull($world, $weapon);
        self::assertSame(2, $weapon->shotsFired, 'the tick that ends the reload can shoot');
        self::assertSame(4, $magazine->reserve);
        self::assertSame(1, $magazine->reloads);
    }

    public function testAReloadKeepsTheRemainingRounds(): void
    {
        $magazine = new WeaponMagazine(capacity: 30, reserve: 10, reloadTicks: 2);
        $magazine->rounds = 25;
        [$world] = $this->shooter($magazine);

        $magazine->reloadRequested = true;
        $this->run_($world, 1);
        self::assertTrue($magazine->isReloading());
        self::assertFalse($magazine->reloadRequested, 'the request is consumed');
        self::assertEqualsWithDelta(0.0, $magazine->reloadProgress(), 1e-9);
        $this->run_($world, 1);
        self::assertEqualsWithDelta(0.5, $magazine->reloadProgress(), 1e-9);
        $this->run_($world, 1);

        self::assertFalse($magazine->isReloading());
        self::assertSame(30, $magazine->rounds);
        self::assertSame(5, $magazine->reserve);
    }

    public function testAShortReserveFillsWhatItCan(): void
    {
        $magazine = new WeaponMagazine(capacity: 10, rounds: 1, reserve: 4, reloadTicks: 1);

        self::assertTrue($magazine->startReload());
        $magazine->tick();

        self::assertSame(5, $magazine->rounds);
        self::assertSame(0, $magazine->reserve);
    }

    public function testThereIsNothingToReloadWhenFullOrOutOfReserve(): void
    {
        self::assertFalse((new WeaponMagazine(capacity: 5, reserve: 9))->startReload());
        self::assertFalse((new WeaponMagazine(capacity: 5, rounds: 0, reserve: 0))->startReload());
    }

    public function testAnUnlimitedReserveNeverRunsOut(): void
    {
        $magazine = new WeaponMagazine(capacity: 5, rounds: 0, reserve: WeaponMagazine::UNLIMITED, reloadTicks: 1);

        $magazine->startReload();
        $magazine->tick();

        self::assertSame(5, $magazine->rounds);
        self::assertSame(WeaponMagazine::UNLIMITED, $magazine->reserve);
        self::assertSame(0, $magazine->addReserve(10));
        $magazine->refill();
        self::assertSame(WeaponMagazine::UNLIMITED, $magazine->reserve);
    }

    public function testResupply(): void
    {
        $magazine = new WeaponMagazine(capacity: 30, reserve: 60, reloadTicks: 90);
        $magazine->rounds = 0;
        $magazine->reserve = 10;

        self::assertSame(20, $magazine->addReserve(20));
        self::assertSame(30, $magazine->addReserve(999), 'capped at the maximum reserve');
        self::assertSame(60, $magazine->reserve);
        self::assertSame(0, $magazine->addReserve(-5));

        $magazine->reserve = 0;
        $magazine->startReload();
        $magazine->refill();
        self::assertSame(30, $magazine->rounds);
        self::assertSame(60, $magazine->reserve);
        self::assertFalse($magazine->isReloading());
    }

    public function testACancelledReloadMovesNothing(): void
    {
        $magazine = new WeaponMagazine(capacity: 10, rounds: 2, reserve: 20, reloadTicks: 5);
        $magazine->startReload();
        $magazine->tick();

        $magazine->cancelReload();

        self::assertFalse($magazine->isReloading());
        self::assertSame(2, $magazine->rounds);
        self::assertSame(20, $magazine->reserve);
    }

    public function testAMalfunctionKeepsTheRoundAndAReloadDoesNotClearIt(): void
    {
        $reliability = new WeaponReliability(condition: 0, worstChance: WeaponReliability::CHANCE_SCALE, clearTicks: 100);
        $magazine = new WeaponMagazine(capacity: 10, rounds: 5, reserve: 20, reloadTicks: 1);
        [$world, , $weapon] = $this->shooter($magazine, $reliability);

        $this->pull($world, $weapon);
        self::assertTrue($reliability->jammed);
        self::assertSame(5, $magazine->rounds);

        $magazine->reloadRequested = true;
        $this->run_($world, 2);
        self::assertSame(10, $magazine->rounds);
        self::assertTrue($reliability->jammed);
    }

    public function testReachingFullHeatLocksTheWeaponUntilItHasCooled(): void
    {
        $reliability = new WeaponReliability(
            heatPerShot: 400,
            coolingPerTick: 1,
            maxHeat: 1000,
            overheatLock: true,
            unlockHeat: 300,
            overheatCoolingPerTick: 100,
        );
        [$world, , $weapon] = $this->shooter(null, $reliability);

        $this->pull($world, $weapon); // 400
        $this->pull($world, $weapon); // 799
        self::assertFalse($reliability->overheated);
        $this->pull($world, $weapon); // the third shot reaches 1000 and still happens
        self::assertTrue($reliability->overheated);
        self::assertSame(3, $weapon->shotsFired);
        self::assertSame(1, $reliability->overheats);

        for ($i = 0; $i < 6; $i++) {
            $this->pull($world, $weapon); // 900 .. 400
        }
        self::assertTrue($reliability->overheated);
        self::assertSame(3, $weapon->shotsFired);

        $this->pull($world, $weapon); // 300: open again, shoots
        self::assertFalse($reliability->overheated);
        self::assertSame(4, $weapon->shotsFired);
    }

    public function testALockedWeaponConsumesNeitherRollsNorRounds(): void
    {
        $reliability = new WeaponReliability(condition: 0, worstChance: 1, overheatLock: true, unlockHeat: 0);
        $reliability->heat = $reliability->maxHeat;
        $reliability->overheated = true;
        $magazine = new WeaponMagazine(capacity: 10);
        [$world, , $weapon] = $this->shooter($magazine, $reliability);

        $this->pull($world, $weapon);

        self::assertFalse($reliability->tryShot());
        self::assertSame(0, $reliability->rolls);
        self::assertSame(0, $weapon->shotsFired);
        self::assertSame(10, $magazine->rounds);
        self::assertSame(0, $weapon->cooldown);
    }

    public function testWithoutTheLockHeatOnlyRaisesTheChanceAsBefore(): void
    {
        $reliability = new WeaponReliability(heatPerShot: 1000, coolingPerTick: 0);
        [$world, , $weapon] = $this->shooter(null, $reliability);

        for ($i = 0; $i < 4; $i++) {
            $this->pull($world, $weapon);
        }

        self::assertSame(4, $weapon->shotsFired);
        self::assertFalse($reliability->overheated);
    }

    public function testAnAmpleMagazineChangesNothingAboutTheShots(): void
    {
        $traces = [];
        foreach ([null, new WeaponMagazine(capacity: 1000)] as $magazine) {
            $reliability = new WeaponReliability(condition: 100, heatPerShot: 60, coolingPerTick: 3, autoClear: true, clearTicks: 4, seed: 9);
            [$world, , $weapon] = $this->shooter($magazine, $reliability, fireRate: 3);
            $trace = [];
            for ($i = 0; $i < 300; $i++) {
                $this->pull($world, $weapon);
                $trace[] = [$weapon->shotsFired, $weapon->cooldown, $reliability->heat, $reliability->rolls, $reliability->jammed];
            }
            $traces[] = $trace;
        }

        self::assertSame($traces[0], $traces[1]);
        self::assertGreaterThan(0, $reliability->failures, 'the run covers malfunctions');
    }

    public function testAnAutoFiringWeaponReloadsByItself(): void
    {
        $magazine = new WeaponMagazine(capacity: 1, reserve: 3, reloadTicks: 2, autoReload: false);
        [$world, , $weapon] = $this->shooter($magazine);
        $weapon->autoFire = true;

        $this->run_($world, 30);

        self::assertSame(4, $weapon->shotsFired);
        self::assertSame(0, $magazine->reserve);
    }

    public function testTheShooterIntentAsksForAReload(): void
    {
        $magazine = new WeaponMagazine(capacity: 10, rounds: 1, reserve: 20, reloadTicks: 2);
        [$world, $shooter] = $this->shooter($magazine);
        $shooter->attach(new ShooterController(mode: ShooterMovement::FirstPerson));
        $shooter->attach(new ShooterIntent(reload: true));

        (new ShooterControllerSystem())->update($world, 1 / 60);

        self::assertTrue($magazine->reloadRequested);
    }

    public function testACompanionReloadsByItselfAndHoldsItsAimMeanwhile(): void
    {
        $world = new World();
        $leader = $world->createEntity();
        $leader->attach(new Transform3D(position: new Vec3(0.0, 0.0, 0.0)));
        $leaderHealth = new Health(maxHp: 10);
        $leaderHealth->team = Team::Player;
        $leader->attach($leaderHealth);
        $mate = $world->createEntity();
        $mate->attach(new Transform3D(position: new Vec3(1.0, 0.0, 0.0)));
        $mateHealth = new Health(maxHp: 10);
        $mateHealth->team = Team::Player;
        $mate->attach($mateHealth);
        $mate->attach(new NavMeshAgent());
        $mate->attach($weapon = new Weapon(mode: WeaponMode::Hitscan, fireRate: 1));
        $mate->attach($magazine = new WeaponMagazine(capacity: 2, rounds: 0, reserve: 4, reloadTicks: 3, autoReload: false));
        $mate->attach($member = new SquadMember(leaderId: $leader->id));
        $enemy = $world->createEntity();
        $enemy->attach(new Transform3D(position: new Vec3(0.0, 0.0, -8.0)));
        $enemyHealth = new Health(maxHp: 100);
        $enemy->attach($enemyHealth);
        $squad = new SquadSystem(new NavGrid(-10, -10, 10, 10, 0.5));
        $weapons = new WeaponSystem();
        $tick = static function () use ($world, $squad, $weapons): void {
            $squad->update($world, 1 / 60);
            $weapons->update($world, 1 / 60);
        };

        $tick(); // reloads although it may not shoot
        self::assertTrue($magazine->isReloading());

        $member->weaponsFree = true;
        $tick();
        $tick();
        self::assertSame(0, $member->aimed, 'no shot is aimed during a reload');

        $tick();
        $tick();
        self::assertSame(2, $weapon->shotsFired);
        self::assertSame(2, $member->aimed);
    }

    public function testRefusesNonsense(): void
    {
        $magazine = new WeaponMagazine(capacity: 0, rounds: null, reserve: -7, reloadTicks: 0);

        self::assertSame(1, $magazine->capacity);
        self::assertSame(1, $magazine->rounds);
        self::assertSame(WeaponMagazine::UNLIMITED, $magazine->reserve);
        self::assertSame(1, $magazine->reloadTicks);
    }

    /** @return array{World, Entity, Weapon, WeaponMagazine} */
    private function shooter(?WeaponMagazine $magazine = null, ?WeaponReliability $reliability = null, int $pellets = 1, int $fireRate = 1): array
    {
        $world = new World();
        $entity = $world->createEntity();
        $entity->attach(new Transform3D());
        $health = new Health(maxHp: 10);
        $health->team = Team::Player;
        $entity->attach($health);
        $entity->attach($weapon = new Weapon(mode: WeaponMode::Hitscan, fireRate: $fireRate, pellets: $pellets));
        if ($magazine !== null) {
            $entity->attach($magazine);
        }
        if ($reliability !== null) {
            $entity->attach($reliability);
        }

        return [$world, $entity, $weapon, $magazine ?? new WeaponMagazine()];
    }

    private function pull(World $world, Weapon $weapon): void
    {
        $weapon->firing = true;
        $this->run_($world, 1);
    }

    private function run_(World $world, int $ticks): void
    {
        $system = new WeaponSystem();
        for ($i = 0; $i < $ticks; $i++) {
            $system->update($world, 1 / 60);
        }
    }
}
