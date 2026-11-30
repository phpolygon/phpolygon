<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Health;
use PHPolygon\Component\MeleeAttack;
use PHPolygon\Component\ShooterGameState;
use PHPolygon\Component\ShooterStatus;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Physics\Raycaster3D;

/**
 * Runs every {@see MeleeAttack}: wind-up while an opposing {@see Health} is in
 * reach, then damage through {@see DamageSystem::damage()}, then recovery. Rests
 * while the {@see ShooterGameState} is not {@see ShooterStatus::Playing}.
 */
class MeleeSystem extends AbstractSystem
{
    private readonly Raycaster3D $raycaster;

    public function __construct(?Raycaster3D $raycaster = null)
    {
        $this->raycaster = $raycaster ?? new Raycaster3D();
    }

    public function update(World $world, float $dt): void
    {
        $state = null;
        foreach ($world->query(ShooterGameState::class) as $entity) {
            $state = $entity->get(ShooterGameState::class);
            break;
        }
        if ($state !== null && $state->status !== ShooterStatus::Playing) {
            return;
        }

        foreach ($world->query(MeleeAttack::class, Health::class, Transform3D::class) as $entity) {
            $attack = $entity->get(MeleeAttack::class);
            $own = $entity->get(Health::class);
            if ($own->dead) {
                continue;
            }
            if ($attack->recovering > 0) {
                $attack->recovering--;
                continue;
            }

            $from = $entity->get(Transform3D::class)->position;

            if ($attack->windingUp === 0) {
                if ($this->target($world, $attack, $own, $from) !== null) {
                    $attack->windingUp = $attack->windup;
                }
                continue;
            }
            if (--$attack->windingUp > 0) {
                continue;
            }

            $target = $this->target($world, $attack, $own, $from);
            if ($target !== null) {
                DamageSystem::damage($world, $target[0], $target[1], $attack->damage, $state);
            }
            $attack->recovering = $attack->cooldown;
        }
    }

    /** @return array{int, Health}|null the nearest opponent in reach */
    private function target(World $world, MeleeAttack $attack, Health $own, Vec3 $from): ?array
    {
        $best = null;
        $bestDistance = $attack->range * $attack->range;
        foreach ($world->query(Health::class, Transform3D::class) as $entity) {
            $health = $entity->get(Health::class);
            if ($health->dead || $health->team === $own->team) {
                continue;
            }
            $to = $entity->get(Transform3D::class)->position;
            $distance = $from->distanceSquaredTo($to);
            if ($distance > $bestDistance) {
                continue;
            }
            if ($attack->requiresLineOfSight && $this->raycaster->segmentBlocked($world, $from, $to)) {
                continue;
            }
            $best = [$entity->id, $health];
            $bestDistance = $distance;
        }

        return $best;
    }
}
