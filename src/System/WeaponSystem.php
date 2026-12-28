<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Health;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Projectile;
use PHPolygon\Component\ShooterGameState;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\Component\WeaponMagazine;
use PHPolygon\Component\WeaponMode;
use PHPolygon\Component\WeaponReliability;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Physics\Raycaster3D;

/**
 * Fires every {@see Weapon} that is off cooldown and either has its per-tick
 * {@see Weapon::$firing} intent set (the player, via
 * {@see ShooterControllerSystem}) or {@see Weapon::$autoFire} on (enemies, which
 * also auto-aim at the nearest player). Projectile weapons spawn a
 * {@see Projectile} entity at the muzzle; hitscan weapons apply damage instantly
 * through {@see DamageSystem::damage()}.
 *
 * A {@see WeaponMagazine} limits the shots and a {@see WeaponReliability} may
 * block the trigger; a weapon without them fires whenever its cooldown allows.
 *
 * Aim is taken from {@see Weapon::$aim} (a unit world-space direction) and falls
 * back to the owner's forward (-Z) when unset.
 */
class WeaponSystem extends AbstractSystem
{
    private readonly Raycaster3D $raycaster;

    public function __construct(?Raycaster3D $raycaster = null)
    {
        $this->raycaster = $raycaster ?? new Raycaster3D();
    }

    public function update(World $world, float $dt): void
    {
        $state = $this->findState($world);

        /** @var list<Vec3> $playerPositions */
        $playerPositions = [];
        foreach ($world->query(Health::class, Transform3D::class) as $entity) {
            $h = $entity->get(Health::class);
            if ($h->team === Team::Player && !$h->dead) {
                $playerPositions[] = $entity->get(Transform3D::class)->position;
            }
        }

        foreach ($world->query(Weapon::class, Transform3D::class) as $entity) {
            $w = $entity->get(Weapon::class);
            $tf = $entity->get(Transform3D::class);

            if ($w->cooldown > 0) {
                $w->cooldown--;
            }

            $reliability = $entity->tryGet(WeaponReliability::class);
            $reliability?->tick();
            $magazine = $entity->tryGet(WeaponMagazine::class);
            $magazine?->tick();

            $health = $entity->tryGet(Health::class);
            $team = $health->team ?? Team::Player;

            $pos = $tf->position;
            $forward = $tf->rotation->rotateVec3(new Vec3(0.0, 0.0, -1.0));

            // Genre-neutral fire decision: fire on an explicit per-tick intent
            // (Weapon::$firing, set by ANY controller — not just the shooter one)
            // or on autoFire. Enemies that fire on their own auto-aim at the
            // nearest player; a player-team auto-firer keeps its preset aim.
            $aim = $w->aim;
            $fire = $w->firing || $w->autoFire;
            if ($w->autoFire && $team === Team::Enemy) {
                $target = $this->nearest($playerPositions, $pos);
                if ($target !== null) {
                    $aim = new Vec3($target->x - $pos->x, $target->y - $pos->y, $target->z - $pos->z);
                }
            }

            $dir = $this->normalizeOr($aim, $forward);

            if ($fire && $w->cooldown <= 0 && !($magazine?->isReloading() ?? false)) {
                if ($magazine !== null && !$magazine->hasRounds()) {
                    // A click at the pace of the weapon.
                    $magazine->dryPulls++;
                    if ($magazine->autoReload || $w->autoFire) {
                        $magazine->startReload();
                    }
                    $w->cooldown = $w->fireRate;
                } elseif ($reliability === null || !$reliability->isBlocked()) {
                    // A malfunction uses up the trigger pull: no shot, normal cooldown.
                    if ($reliability === null || $reliability->tryShot()) {
                        $muzzleWorld = $this->muzzleWorld($pos, $tf, $w->muzzleOffset);
                        if ($w->mode === WeaponMode::Projectile) {
                            $this->spawnProjectile($world, $w, $muzzleWorld, $dir, $team);
                        } else {
                            $this->hitscan($world, $w, $muzzleWorld, $dir, $team, $state);
                        }
                        $w->shotsFired++;
                        if ($magazine !== null) {
                            $magazine->rounds--;
                        }
                    }
                    $w->cooldown = $w->fireRate;
                }
            }

            // The player's intent is per-tick; consume it.
            $w->firing = false;
        }
    }

    private function spawnProjectile(World $world, Weapon $w, Vec3 $muzzle, Vec3 $dir, Team $team): void
    {
        $s = $w->projectileScale;
        $entity = $world->createEntity();
        $entity->attach(new Transform3D(position: $muzzle, scale: new Vec3($s, $s, $s)));
        $entity->attach(new MeshRenderer(meshId: $w->projectileMeshId, materialId: $w->projectileMaterialId));
        $entity->attach(new Projectile(
            velocity: new Vec3($dir->x * $w->projectileSpeed, $dir->y * $w->projectileSpeed, $dir->z * $w->projectileSpeed),
            damage: $w->damage,
            lifetime: $w->projectileLifetime,
            team: $team,
            hitRadius: max(0.1, 0.5 * $s),
            stoppedByColliders: $w->requiresLineOfSight,
        ));
    }

    /**
     * One shot of one or more pellets. All of them are resolved against the world
     * as it was when the trigger was pulled and each target is damaged once with
     * the sum, so invulnerability frames do not swallow pellets of the same shot.
     */
    private function hitscan(World $world, Weapon $weapon, Vec3 $origin, Vec3 $dir, Team $team, ?ShooterGameState $state): void
    {
        /** @var array<int, array{Health, float}> $hits target id => health, damage */
        $hits = [];
        $ends = [];
        for ($pellet = 0; $pellet < $weapon->pellets; $pellet++) {
            $direction = $weapon->spread > 0.0 ? $this->scatter($dir, $weapon, $pellet) : $dir;
            [$end, $id, $health] = $this->trace($world, $weapon, $origin, $direction, $team);
            $ends[] = $end;
            if ($health !== null) {
                $hits[$id] = [$health, ($hits[$id][1] ?? 0.0) + $weapon->damage];
            }
        }
        $weapon->lastShotEnds = $ends;
        $weapon->lastShotEnd = $ends[0] ?? null;
        foreach ($hits as $id => [$health, $damage]) {
            DamageSystem::damage($world, $id, $health, $damage, $state);
        }
    }

    /**
     * The direction of one pellet inside the cone. It depends on the shot's number
     * and the pellet's alone: no random state, the same run gives the same shots.
     * The pellets are dealt over rings from the middle outwards, so a shot covers
     * the cone instead of clumping.
     */
    private function scatter(Vec3 $dir, Weapon $weapon, int $pellet): Vec3
    {
        $unit = static fn(string $of): float => hexdec(hash('xxh32', $of)) / 4294967296.0;
        $shot = $weapon->shotsFired;
        $off = $weapon->spread * sqrt(($pellet + $unit("$shot:$pellet")) / $weapon->pellets);
        // Golden angle from pellet to pellet, the whole pattern turned anew for each shot.
        $around = $pellet * 2.399963229728653 + $unit("$shot") * 2.0 * M_PI;

        // Two unit vectors across the aim.
        $side = abs($dir->y) < 0.99
            ? $this->normalizeOr(new Vec3(-$dir->z, 0.0, $dir->x), $dir)
            : $this->normalizeOr(new Vec3(0.0, $dir->z, -$dir->y), $dir);
        $up = new Vec3(
            $side->y * $dir->z - $side->z * $dir->y,
            $side->z * $dir->x - $side->x * $dir->z,
            $side->x * $dir->y - $side->y * $dir->x,
        );
        $forward = cos($off);
        $a = sin($off) * cos($around);
        $b = sin($off) * sin($around);

        return new Vec3(
            $dir->x * $forward + $side->x * $a + $up->x * $b,
            $dir->y * $forward + $side->y * $a + $up->y * $b,
            $dir->z * $forward + $side->z * $a + $up->z * $b,
        );
    }

    /** @return array{Vec3, int, ?Health} where the ray ended and what it hit */
    private function trace(World $world, Weapon $weapon, Vec3 $origin, Vec3 $dir, Team $team): array
    {
        $range = $weapon->range;
        $bestT = INF;
        $bestId = -1;
        $bestHealth = null;
        foreach ($world->query(Health::class, Transform3D::class) as $entity) {
            $h = $entity->get(Health::class);
            if ($h->dead || $h->team === $team) {
                continue;
            }
            $c = $entity->get(Transform3D::class)->position;
            $ox = $c->x - $origin->x;
            $oy = $c->y - $origin->y;
            $oz = $c->z - $origin->z;
            $t = $ox * $dir->x + $oy * $dir->y + $oz * $dir->z; // projection onto ray
            if ($t < 0.0 || $t > $range) {
                continue;
            }
            $perp2 = ($ox * $ox + $oy * $oy + $oz * $oz) - $t * $t; // squared miss distance
            $r = $h->contactRadius;
            if ($perp2 <= $r * $r && $t < $bestT) {
                $bestT = $t;
                $bestId = $entity->id;
                $bestHealth = $h;
            }
        }
        $reach = $bestHealth !== null ? $bestT : $range;
        $end = new Vec3($origin->x + $dir->x * $reach, $origin->y + $dir->y * $reach, $origin->z + $dir->z * $reach);
        // Whatever hides the nearest target also hides every target behind it.
        if ($weapon->requiresLineOfSight && $this->raycaster->segmentBlocked($world, $origin, $end)) {
            return [$end, -1, null];
        }

        return [$end, $bestId, $bestHealth];
    }
    /** Owner-local muzzle offset rotated into world space and added to the owner position. */
    private function muzzleWorld(Vec3 $pos, Transform3D $tf, Vec3 $offset): Vec3
    {
        $r = $tf->rotation->rotateVec3($offset);
        return new Vec3($pos->x + $r->x, $pos->y + $r->y, $pos->z + $r->z);
    }

    /** @param list<Vec3> $positions */
    private function nearest(array $positions, Vec3 $from): ?Vec3
    {
        $best = null;
        $bestD = INF;
        foreach ($positions as $p) {
            $d = ($p->x - $from->x) ** 2 + ($p->y - $from->y) ** 2 + ($p->z - $from->z) ** 2;
            if ($d < $bestD) {
                $bestD = $d;
                $best = $p;
            }
        }
        return $best;
    }

    private function normalizeOr(Vec3 $v, Vec3 $fallback): Vec3
    {
        $len = sqrt($v->x * $v->x + $v->y * $v->y + $v->z * $v->z);
        if ($len < 1e-6) {
            return $fallback;
        }
        return new Vec3($v->x / $len, $v->y / $len, $v->z / $len);
    }

    private function findState(World $world): ?ShooterGameState
    {
        foreach ($world->query(ShooterGameState::class) as $entity) {
            return $entity->get(ShooterGameState::class);
        }
        return null;
    }
}
