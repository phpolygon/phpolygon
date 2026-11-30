<?php

declare(strict_types=1);

namespace PHPolygon\Benchmarks\Micro\System;

use PhpBench\Attributes as Bench;
use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\Health;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\Component\WeaponMode;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\Physics3DSystem;
use PHPolygon\System\ProjectileSystem;
use PHPolygon\System\WeaponSystem;

/**
 * One combat tick with 32 shooters, 40 wall boxes and everybody firing every
 * tick: the plain path against the opt-in line-of-sight check.
 *
 * Run: vendor/bin/phpbench run benchmarks/micro/System/ShooterCombatBench.php --report=aggregate
 */
#[Bench\BeforeMethods('setUp')]
final class ShooterCombatBench
{
    private World $plain;
    private World $sighted;
    private WeaponSystem $weapons;
    private ProjectileSystem $projectiles;

    public function setUp(): void
    {
        $this->weapons = new WeaponSystem();
        $this->projectiles = new ProjectileSystem();
        $this->plain = $this->world(false);
        $this->sighted = $this->world(true);
    }

    public function benchPlainTick(): void
    {
        $this->tick($this->plain);
    }

    public function benchLineOfSightTick(): void
    {
        $this->tick($this->sighted);
    }

    private function tick(World $world): void
    {
        $this->weapons->update($world, 1.0 / 60.0);
        $this->projectiles->update($world, 1.0 / 60.0);
    }

    private function world(bool $lineOfSight): World
    {
        $world = new World();
        for ($i = 0; $i < 40; $i++) {
            $world->createEntity()
                ->attach(new Transform3D(new Vec3(($i % 8) * 6.0 - 21.0, 1.0, intdiv($i, 8) * 6.0 - 40.0)))
                ->attach(new BoxCollider3D(size: new Vec3(2.0, 2.0, 2.0)));
        }
        for ($i = 0; $i < 32; $i++) {
            $world->createEntity()
                ->attach(new Transform3D(new Vec3($i - 16.0, 1.0, 0.0)))
                ->attach(new Health(maxHp: 1_000_000_000, team: $i % 2 === 0 ? Team::Player : Team::Enemy))
                ->attach(new Weapon(
                    mode: $i % 4 === 0 ? WeaponMode::Projectile : WeaponMode::Hitscan,
                    fireRate: 1,
                    projectileLifetime: 8,
                    autoFire: true,
                    requiresLineOfSight: $lineOfSight,
                ));
        }
        (new Physics3DSystem())->update($world, 0.0);

        return $world;
    }
}
