<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\Armor;
use PHPolygon\Component\Awareness;
use PHPolygon\Component\AwarenessState;
use PHPolygon\Component\Health;
use PHPolygon\Component\Perception;
use PHPolygon\Component\ShooterGameState;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\Component\WeaponMode;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\AwarenessSystem;
use PHPolygon\System\DamageSystem;
use PHPolygon\System\PerceptionSystem;
use PHPolygon\System\WeaponSystem;

class ArmorTest extends TestCase
{
    public function testWithoutArmorAHitIsRoundedUpAsBefore(): void
    {
        [$world, $target, $health] = $this->target();

        DamageSystem::damage($world, $target->id, $health, 1.5, null);

        self::assertSame(98, $health->hp);
    }

    public function testArmorKeepsItsShareOfAHit(): void
    {
        [$world, $target, $health] = $this->target(new Armor(absorption: 0.4));

        DamageSystem::damage($world, $target->id, $health, 10.0, null);

        self::assertSame(94, $health->hp);
        $armor = $target->get(Armor::class);
        self::assertSame(1, $armor->hits);
        self::assertEqualsWithDelta(4.0, $armor->absorbed, 1e-9);
    }

    public function testSmallHitsAreAbsorbedExactlyOverTime(): void
    {
        [$world, $target, $health] = $this->target(new Armor(absorption: 0.5));

        $after = [];
        for ($i = 0; $i < 4; $i++) {
            DamageSystem::damage($world, $target->id, $health, 1.0, null);
            $after[] = $health->hp;
        }

        // Never more protective than the share: the first hit is not free.
        self::assertSame([99, 99, 98, 98], $after);
    }

    public function testFractionalHitsLoseTheSameShare(): void
    {
        [$world, $target, $health] = $this->target(new Armor(absorption: 1.0));
        DamageSystem::damage($world, $target->id, $health, 1.5, null);
        self::assertSame(100, $health->hp, 'held back completely');

        [$world, $target, $health] = $this->target(new Armor(absorption: 0.5));
        for ($i = 0; $i < 8; $i++) {
            DamageSystem::damage($world, $target->id, $health, 0.25, null);
        }
        // Unarmored these cost 8 points, one each.
        self::assertSame(96, $health->hp);
    }

    public function testArmorThatProtectsNothingChangesNothing(): void
    {
        [$world, $target, $health] = $this->target(new Armor(absorption: 0.5, condition: 0));

        DamageSystem::damage($world, $target->id, $health, 1.5, null);
        DamageSystem::damage($world, $target->id, $health, 1.5, null);

        self::assertSame(96, $health->hp);
    }

    public function testProtectionFallsWithTheCondition(): void
    {
        $armor = new Armor(absorption: 0.6, minAbsorption: 0.2, maxCondition: 200);
        self::assertEqualsWithDelta(0.6, $armor->protection(), 1e-9);
        $armor->condition = 100;
        self::assertEqualsWithDelta(0.4, $armor->protection(), 1e-9);
        $armor->condition = -5;
        self::assertEqualsWithDelta(0.2, $armor->protection(), 1e-9);
        $armor->condition = 999;
        self::assertEqualsWithDelta(0.6, $armor->protection(), 1e-9);
    }

    public function testAbsorbedDamageWearsTheArmor(): void
    {
        [$world, $target, $health] = $this->target(new Armor(absorption: 0.5, condition: 100, maxCondition: 100, wearPerDamage: 0.5));
        $armor = $target->get(Armor::class);

        DamageSystem::damage($world, $target->id, $health, 3.0, null); // 1.5 absorbed, 0.75 wear
        self::assertSame(100, $armor->condition);
        DamageSystem::damage($world, $target->id, $health, 3.0, null);
        self::assertSame(99, $armor->condition);

        $armor->minAbsorption = 0.5;
        $armor->condition = 1;
        DamageSystem::damage($world, $target->id, $health, 40.0, null);
        self::assertSame(0, $armor->condition, 'the condition stops at zero');
    }

    public function testArmorDoesNotWearByDefault(): void
    {
        [$world, $target, $health] = $this->target(new Armor(absorption: 0.5));

        DamageSystem::damage($world, $target->id, $health, 50.0, null);

        self::assertSame($target->get(Armor::class)->maxCondition, $target->get(Armor::class)->condition);
    }

    public function testASwallowedHitDoesNotTouchTheArmor(): void
    {
        [$world, $target, $health] = $this->target(new Armor(absorption: 0.5, wearPerDamage: 1.0));
        $armor = $target->get(Armor::class);

        $health->invuln = 3;
        DamageSystem::damage($world, $target->id, $health, 10.0, null);
        $health->invuln = 0;
        DamageSystem::damage($world, $target->id, $health, 0.0, null);
        $health->dead = true;
        DamageSystem::damage($world, $target->id, $health, 10.0, null);

        self::assertSame(0, $armor->hits);
        self::assertSame($armor->maxCondition, $armor->condition);
    }

    public function testAFullyAbsorbedHitStillGrantsInvulnerability(): void
    {
        [$world, $target, $health] = $this->target(new Armor(absorption: 1.0));
        $health->invulnFrames = 30;

        DamageSystem::damage($world, $target->id, $health, 10.0, null);

        self::assertSame(100, $health->hp);
        self::assertSame(30, $health->invuln);
    }

    public function testTheRefillOfALostLifeLeavesTheArmorAsItIs(): void
    {
        [$world, $target, $health] = $this->target(new Armor(absorption: 0.5, wearPerDamage: 0.1), Team::Player);
        $state = new ShooterGameState();
        $state->lives = 2;

        DamageSystem::damage($world, $target->id, $health, 400.0, $state);

        self::assertSame(1, $state->lives);
        self::assertSame(100, $health->hp);
        self::assertSame($target->get(Armor::class)->maxCondition - 20, $target->get(Armor::class)->condition);
    }

    public function testThePelletsOfOneShotAreAbsorbedAsOneHit(): void
    {
        [$world, $target] = $this->target(new Armor(absorption: 0.5), null, new Vec3(0.0, 0.0, -5.0));
        $shooter = $world->createEntity();
        $shooter->attach(new Transform3D());
        $shooter->attach($own = new Health(maxHp: 10));
        $own->team = Team::Player;
        $shooter->attach($weapon = new Weapon(mode: WeaponMode::Hitscan, damage: 3.0, pellets: 4));
        $weapon->firing = true;

        (new WeaponSystem())->update($world, 1 / 60);

        self::assertSame(1, $target->get(Armor::class)->hits);
        self::assertSame(94, $target->get(Health::class)->hp);
    }

    public function testAHitTheArmorHeldBackStillAlertsAWatcher(): void
    {
        [$world, $target, $health] = $this->target(new Armor(absorption: 1.0));
        $target->attach($perception = new Perception(sightRange: 0.0, proximityRange: 0.0));
        $system = new PerceptionSystem();
        $system->update($world, 1 / 60);
        self::assertFalse($perception->alerted);

        DamageSystem::damage($world, $target->id, $health, 5.0, null);
        $system->update($world, 1 / 60);

        self::assertTrue($perception->alerted);
    }

    public function testAHitTheArmorHeldBackRaisesTheAlarmOfTheSenses(): void
    {
        [$world, $target, $health] = $this->target(new Armor(absorption: 1.0));
        $target->attach($awareness = new Awareness(sightRange: 0.0));
        $system = new AwarenessSystem();
        $system->update($world, 1 / 60);
        self::assertSame(AwarenessState::Unaware, $awareness->state);

        DamageSystem::damage($world, $target->id, $health, 5.0, null);
        $system->update($world, 1 / 60);

        self::assertNotSame(AwarenessState::Unaware, $awareness->state);
    }

    public function testDamageOfTheSystemGoesThroughTheArmor(): void
    {
        [$world, , $health] = $this->target(new Armor(absorption: 0.5), Team::Player);
        $enemy = $world->createEntity();
        $enemy->attach(new Transform3D());
        $enemy->attach(new Health(maxHp: 1, team: Team::Enemy, contactDamage: 10.0));

        (new DamageSystem())->update($world, 1 / 60);

        self::assertSame(95, $health->hp);
    }

    public function testRefusesNonsense(): void
    {
        $armor = new Armor(absorption: 3.0, minAbsorption: -1.0, condition: 50, maxCondition: 0, wearPerDamage: -2.0);

        self::assertSame(1.0, $armor->absorption);
        self::assertSame(0.0, $armor->minAbsorption);
        self::assertSame(1, $armor->maxCondition);
        self::assertSame(0.0, $armor->wearPerDamage);
    }

    /** @return array{World, Entity, Health} */
    private function target(?Armor $armor = null, ?Team $team = null, ?Vec3 $position = null): array
    {
        $world = new World();
        $entity = $world->createEntity();
        $entity->attach(new Transform3D(position: $position ?? Vec3::zero()));
        $health = new Health(maxHp: 100);
        $health->team = $team ?? Team::Enemy;
        $entity->attach($health);
        if ($armor !== null) {
            $entity->attach($armor);
        }

        return [$world, $entity, $health];
    }
}
