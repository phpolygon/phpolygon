<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Health;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\SquadMember;
use PHPolygon\Component\SquadOrder;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\Component\WeaponMagazine;
use PHPolygon\Component\WeaponReliability;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;
use PHPolygon\Physics\Raycaster3D;

/**
 * Moves every {@see SquadMember} by its order and lets it shoot at the nearest
 * opponent it can see. A member reloads an empty {@see WeaponMagazine} by itself. Run it before {@see NavigationSystem} and
 * {@see WeaponSystem}. Sight needs the colliders processed by
 * {@see Physics3DSystem}. Deterministic.
 */
class SquadSystem extends AbstractSystem
{
    private const REPATH_TICKS = 20;

    /** A member this close to its place stays put. */
    private const SLACK = 1.0;

    /** Formation places [right, back] in metres, relative to the anchor's facing. */
    private const FORMATION = [[-2.0, 1.5], [2.0, 1.5], [0.0, 3.0], [-3.5, 3.0], [3.5, 3.0], [0.0, 4.5]];

    /** Radians a shot that is meant to miss is turned aside. */
    private const MISS_ANGLE = 0.2;

    private readonly Raycaster3D $raycaster;

    public function __construct(private readonly NavGrid $grid, ?Raycaster3D $raycaster = null)
    {
        $this->raycaster = $raycaster ?? new Raycaster3D();
    }

    /** Give every member of this leader the same order. A move order needs a target. */
    public static function order(World $world, int $leaderId, SquadOrder $order, ?Vec3 $target = null): void
    {
        if ($order === SquadOrder::Move && $target === null) {
            throw new \InvalidArgumentException('A move order needs a target.');
        }
        foreach ($world->query(SquadMember::class) as $entity) {
            $member = $entity->get(SquadMember::class);
            if ($member->leaderId !== $leaderId) {
                continue;
            }
            $member->order = $order;
            $member->target = $order === SquadOrder::Move ? $target : null;
            $member->repathIn = 0;
            $entity->tryGet(NavMeshAgent::class)?->stop();
        }
    }

    public function update(World $world, float $dt): void
    {
        /** @var array<int, array{Team, Vec3, float}> $bodies team, position, facing yaw */
        $bodies = [];
        foreach ($world->query(Health::class, Transform3D::class) as $entity) {
            $health = $entity->get(Health::class);
            if (!$health->dead) {
                $transform = $entity->get(Transform3D::class);
                $forward = $transform->rotation->rotateVec3(new Vec3(0.0, 0.0, -1.0));
                $bodies[$entity->id] = [$health->team, $transform->position, atan2(-$forward->x, -$forward->z)];
            }
        }

        foreach ($world->query(SquadMember::class, NavMeshAgent::class, Transform3D::class, Health::class) as $entity) {
            $member = $entity->get(SquadMember::class);
            $agent = $entity->get(NavMeshAgent::class);
            $health = $entity->get(Health::class);
            if ($health->dead) {
                $agent->stop();
                continue;
            }
            $transform = $entity->get(Transform3D::class);
            $this->move($member, $agent, $transform->position, $bodies[$member->leaderId] ?? null);

            $weapon = $entity->tryGet(Weapon::class);
            $magazine = $entity->tryGet(WeaponMagazine::class);
            if ($magazine !== null && !$magazine->hasRounds()) {
                $magazine->reloadRequested = true;
            }
            if ($weapon !== null && $member->weaponsFree) {
                // A shot that cannot happen must not use up a place in the miss sequence.
                // As with the cooldown, a reload in its last tick is over by the time the weapon fires.
                $ready = ($magazine === null || $magazine->reloading === 1 || ($magazine->hasRounds() && !$magazine->isReloading()))
                    && !($entity->tryGet(WeaponReliability::class)->overheated ?? false);
                $this->engage($world, $member, $agent, $transform, $weapon, $health->team, $bodies, $ready);
            }
        }
    }

    /** @param array{Team, Vec3, float}|null $leader */
    private function move(SquadMember $member, NavMeshAgent $agent, Vec3 $position, ?array $leader): void
    {
        $goal = match ($member->order) {
            SquadOrder::Follow => $leader === null ? null : $this->place($member->slot, $leader[1], $leader[2]),
            SquadOrder::Move => $member->target === null ? null : $this->place($member->slot, $member->target, 0.0),
            SquadOrder::Hold => null,
        };
        if ($goal === null) {
            $agent->stop();
            return;
        }
        $dx = $goal->x - $position->x;
        $dz = $goal->z - $position->z;
        if ($dx * $dx + $dz * $dz <= self::SLACK ** 2) {
            $agent->stop();
            $member->repathIn = 0;
            return;
        }
        if ($member->repathIn > 0) {
            $member->repathIn--;
            return;
        }
        $member->repathIn = self::REPATH_TICKS;
        $path = $this->grid->findPath($position, $goal);
        if ($path !== null) {
            $agent->followPath($path);
        }
    }

    /** The formation place beside an anchor facing $yaw; the anchor itself where the place is blocked. */
    private function place(int $slot, Vec3 $anchor, float $yaw): Vec3
    {
        [$right, $back] = self::FORMATION[$slot % count(self::FORMATION)];
        $spot = new Vec3(
            $anchor->x + cos($yaw) * $right + sin($yaw) * $back,
            $anchor->y,
            $anchor->z - sin($yaw) * $right + cos($yaw) * $back,
        );

        return $this->grid->isWalkable($spot) && $this->grid->lineWalkable($anchor, $spot) ? $spot : $anchor;
    }

    /** @param array<int, array{Team, Vec3, float}> $bodies */
    private function engage(
        World $world,
        SquadMember $member,
        NavMeshAgent $agent,
        Transform3D $transform,
        Weapon $weapon,
        Team $own,
        array $bodies,
        bool $ready,
    ): void {
        // Only look for a target when the weapon can fire this tick.
        if ($weapon->cooldown > 1) {
            return;
        }
        $muzzle = $transform->position->add($transform->rotation->rotateVec3($weapon->muzzleOffset));
        $target = null;
        $best = $member->engageRange ** 2;
        foreach ($bodies as [$team, $position]) {
            if ($team === $own || $team === Team::Neutral) {
                continue;
            }
            $distance = $muzzle->distanceSquaredTo($position);
            if ($distance <= $best && !$this->raycaster->segmentBlocked($world, $muzzle, $position)) {
                $target = $position;
                $best = $distance;
            }
        }
        if ($target === null) {
            return;
        }
        if (!$agent->hasPath) {
            $yaw = atan2($target->x - $transform->position->x, $target->z - $transform->position->z);
            $transform->rotation = Quaternion::fromEuler(0.0, $yaw + $agent->yawOffset, 0.0);
            $agent->yaw = $yaw;
            $muzzle = $transform->position->add($transform->rotation->rotateVec3($weapon->muzzleOffset));
        }
        if (!$ready) {
            return;
        }
        $aim = $target->sub($muzzle);
        // Spread the misses evenly over the shots, so a run stays reproducible.
        if (fmod(++$member->aimed * 0.6180339887, 1.0) >= $member->accuracy) {
            $aim = Quaternion::fromEuler(0.0, self::MISS_ANGLE, 0.0)->rotateVec3($aim);
        }
        $weapon->aim = $aim;
        $weapon->firing = true;
    }
}
