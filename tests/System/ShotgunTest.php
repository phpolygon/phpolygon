<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\Health;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\SquadMember;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\Component\WeaponMode;
use PHPolygon\Component\WeaponReliability;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;
use PHPolygon\System\Physics3DSystem;
use PHPolygon\System\SquadSystem;
use PHPolygon\System\WeaponSystem;
use PHPUnit\Framework\TestCase;

class ShotgunTest extends TestCase
{
    private const DT = 1.0 / 60.0;

    public function testOnePullIsOneShotAndEveryPelletDoesItsDamage(): void
    {
        $world = $this->world(new WeaponSystem());
        $weapon = $this->shotgun(pellets: 8, spread: 0.0);
        $reliability = new WeaponReliability();
        $this->gunner($world, $weapon)->attach($reliability);
        $target = $this->target($world, 0.0, -5.0);

        $world->update(self::DT);

        $this->assertSame(1, $weapon->shotsFired);
        $this->assertSame(100 - 8, $target->get(Health::class)->hp);
        $this->assertCount(8, $weapon->lastShotEnds);
        $reference = new WeaponReliability();
        $reference->tryShot();
        $this->assertEquals($reference, $reliability, 'one pull wears the weapon once');
    }

    public function testInvulnerabilityFramesDoNotSwallowThePelletsOfTheSameShot(): void
    {
        $world = $this->world(new WeaponSystem());
        $this->gunner($world, $this->shotgun(pellets: 6, spread: 0.0));
        $target = $this->target($world, 0.0, -5.0, invulnFrames: 30);

        $world->update(self::DT);

        $this->assertSame(100 - 6, $target->get(Health::class)->hp);
    }

    public function testPelletsScatterInsideTheConeAndTheSameShotScattersTheSameWay(): void
    {
        $spread = 0.1;
        $run = function () use ($spread): array {
            $world = $this->world(new WeaponSystem());
            $weapon = $this->shotgun(pellets: 12, spread: $spread);
            $this->gunner($world, $weapon);
            $shots = [];
            for ($i = 0; $i < 3; $i++) {
                $weapon->firing = true;
                $world->update(self::DT);
                $shots[] = $weapon->lastShotEnds;
            }

            return $shots;
        };
        $shots = $run();

        $this->assertEquals($shots, $run());
        $this->assertNotEquals($shots[0], $shots[1], 'the next shot has its own pattern');
        $angles = [];
        foreach ($shots as $ends) {
            foreach ($ends as $end) {
                $direction = $end->sub(new Vec3(0.0, 0.0, -1.0))->normalize();
                $angles[] = acos(min(1.0, -$direction->z));
            }
        }
        $this->assertLessThanOrEqual($spread + 1e-9, max($angles));
        $this->assertGreaterThan($spread / 2, max($angles));
    }

    public function testAWideConeMissesWithSomePellets(): void
    {
        $world = $this->world(new WeaponSystem());
        $this->gunner($world, $this->shotgun(pellets: 40, spread: 0.3));
        $target = $this->target($world, 0.0, -6.0);

        $world->update(self::DT);

        $hits = 100 - $target->get(Health::class)->hp;
        $this->assertGreaterThan(0, $hits);
        $this->assertLessThan(40, $hits);
    }

    public function testLineOfSightAppliesToEveryPelletByItself(): void
    {
        $world = $this->world(new Physics3DSystem(), new WeaponSystem());
        // A wall that hides the right half of what lies behind it.
        $world->createEntity()
            ->attach(new Transform3D(new Vec3(5.0, 0.0, -3.0)))
            ->attach(new BoxCollider3D(size: new Vec3(10.0, 10.0, 0.2)));
        $weapon = $this->shotgun(pellets: 40, spread: 0.06, requiresLineOfSight: true);
        $this->gunner($world, $weapon);
        $target = $this->target($world, 0.0, -6.0, radius: 2.0);

        $world->update(self::DT);

        $hits = 100 - $target->get(Health::class)->hp;
        $this->assertGreaterThan(0, $hits);
        $this->assertLessThan(40, $hits);
    }

    public function testASquadMemberAimsAShotgunLikeAnyOtherWeapon(): void
    {
        $world = $this->world(new SquadSystem(new NavGrid(-30.0, -30.0, 30.0, 30.0)), new WeaponSystem());
        $leader = $world->createEntity();
        $leader->attach(new Transform3D(new Vec3(3.0, 0.0, 0.0)))->attach(new Health(team: Team::Player));
        $weapon = $this->shotgun(pellets: 5, spread: 0.02);
        $weapon->firing = false;
        $member = new SquadMember($leader->id);
        $member->weaponsFree = true;
        $this->gunner($world, $weapon)->attach($member)->attach(new NavMeshAgent());
        $target = $this->target($world, 0.0, -6.0);

        $world->update(self::DT);

        $this->assertSame(1, $weapon->shotsFired);
        $this->assertSame(95, $target->get(Health::class)->hp);
    }

    private function shotgun(int $pellets, float $spread, bool $requiresLineOfSight = false): Weapon
    {
        $weapon = new Weapon(
            mode: WeaponMode::Hitscan,
            fireRate: 1,
            damage: 1.0,
            requiresLineOfSight: $requiresLineOfSight,
            pellets: $pellets,
            spread: $spread,
        );
        $weapon->firing = true;

        return $weapon;
    }

    private function world(\PHPolygon\ECS\SystemInterface ...$systems): World
    {
        $world = new World();
        foreach ($systems as $system) {
            $world->addSystem($system);
        }

        return $world;
    }

    private function gunner(World $world, Weapon $weapon): Entity
    {
        $entity = $world->createEntity();
        $entity->attach(new Transform3D(new Vec3(0.0, 0.0, 0.0)))
            ->attach(new Health(team: Team::Player))
            ->attach($weapon);

        return $entity;
    }

    private function target(World $world, float $x, float $z, float $radius = 0.5, int $invulnFrames = 0): Entity
    {
        $entity = $world->createEntity();
        $entity->attach(new Transform3D(new Vec3($x, 0.0, $z)))
            ->attach(new Health(maxHp: 100, team: Team::Enemy, contactRadius: $radius, invulnFrames: $invulnFrames));

        return $entity;
    }
}
