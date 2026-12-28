<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Armor;
use PHPolygon\Component\Health;
use PHPolygon\Component\Perception;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Physics\Raycaster3D;

/**
 * Alerts every {@see Perception}: by sight, proximity, damage, the noise of
 * opposing shots and the calls of allies. A call is not passed on, so one shot
 * does not wake a whole map. Run it before the systems that act on the result;
 * shots of the previous tick are heard. Sight needs the colliders processed by
 * {@see Physics3DSystem}.
 */
class PerceptionSystem extends AbstractSystem
{
    private readonly Raycaster3D $raycaster;

    public function __construct(?Raycaster3D $raycaster = null)
    {
        $this->raycaster = $raycaster ?? new Raycaster3D();
    }

    public function update(World $world, float $dt): void
    {
        /** @var list<array{Team, Vec3}> $opponents */
        $opponents = [];
        foreach ($world->query(Health::class, Transform3D::class) as $entity) {
            $health = $entity->get(Health::class);
            if (!$health->dead) {
                $opponents[] = [$health->team, $entity->get(Transform3D::class)->position];
            }
        }

        /** @var list<array{Team, Vec3, float}> $noises */
        $noises = [];
        foreach ($world->query(Weapon::class, Health::class, Transform3D::class) as $entity) {
            $weapon = $entity->get(Weapon::class);
            if ($weapon->shotsFired > $weapon->shotsHeard) {
                $weapon->shotsHeard = $weapon->shotsFired;
                if ($weapon->noiseRadius > 0.0) {
                    $noises[] = [
                        $entity->get(Health::class)->team,
                        $entity->get(Transform3D::class)->position,
                        $weapon->noiseRadius,
                    ];
                }
            }
        }

        /** @var list<array{Team, Vec3, float}> $calls */
        $calls = [];
        foreach ($world->query(Perception::class, Health::class, Transform3D::class) as $entity) {
            $perception = $entity->get(Perception::class);
            $health = $entity->get(Health::class);
            if ($perception->alerted || $health->dead) {
                continue;
            }
            $position = $entity->get(Transform3D::class)->position;
            if ($health->hp < $health->maxHp
                || ($entity->tryGet(Armor::class)->hits ?? 0) > 0
                || $this->hears($noises, $health->team, $position)
                || $this->notices($world, $perception, $health->team, $position, $opponents)) {
                $perception->alerted = true;
                if ($perception->callRadius > 0.0) {
                    $calls[] = [$health->team, $position, $perception->callRadius];
                }
            }
        }

        if ($calls === []) {
            return;
        }
        foreach ($world->query(Perception::class, Health::class, Transform3D::class) as $entity) {
            $perception = $entity->get(Perception::class);
            $team = $entity->get(Health::class)->team;
            $position = $entity->get(Transform3D::class)->position;
            foreach ($calls as [$caller, $from, $radius]) {
                if ($caller === $team && $position->distanceSquaredTo($from) <= $radius * $radius) {
                    $perception->alerted = true;
                    break;
                }
            }
        }
    }

    /** @param list<array{Team, Vec3, float}> $noises */
    private function hears(array $noises, Team $own, Vec3 $position): bool
    {
        foreach ($noises as [$team, $from, $radius]) {
            if ($team !== $own && $position->distanceSquaredTo($from) <= $radius * $radius) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{Team, Vec3}> $opponents */
    private function notices(World $world, Perception $perception, Team $own, Vec3 $position, array $opponents): bool
    {
        $eye = new Vec3($position->x, $position->y + $perception->eyeHeight, $position->z);
        foreach ($opponents as [$team, $target]) {
            if ($team === $own) {
                continue;
            }
            $distance = $position->distanceSquaredTo($target);
            if ($distance <= $perception->proximityRange ** 2) {
                return true;
            }
            if ($distance <= $perception->sightRange ** 2
                && !$this->raycaster->segmentBlocked($world, $eye, $target)) {
                return true;
            }
        }

        return false;
    }
}
