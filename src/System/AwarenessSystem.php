<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Armor;
use PHPolygon\Component\Awareness;
use PHPolygon\Component\AwarenessState;
use PHPolygon\Component\Health;
use PHPolygon\Component\Team;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Weapon;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Event\AwarenessChanged;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Math\Vec3;
use PHPolygon\Physics\Raycaster3D;
use PHPolygon\Tactics\Noise;
use PHPolygon\Tactics\NoiseBoard;

/**
 * Drives every {@see Awareness}: sight cone, noises ({@see NoiseBoard} and, with `$hearsShots`, the shots of
 * {@see Weapon::$noiseRadius}), damage, calls of allies, search and forgetting. A call is not passed on. Run it
 * before the systems that act on the result, after {@see Physics3DSystem} has processed the colliders.
 * Everything is decided from the state at the start of the update, in entity order: no random numbers, no threads.
 */
class AwarenessSystem extends AbstractSystem
{
    private readonly Raycaster3D $raycaster;

    private int $tick = 0;

    /** @var array<int, int> entity => shots already heard */
    private array $heard = [];

    /**
     * @param int $sightEveryTicks each observer looks every n-th update only (spread by entity id); the gain is
     *                             scaled up, so suspicion rises as fast
     */
    public function __construct(
        private readonly ?NoiseBoard $noises = null,
        ?Raycaster3D $raycaster = null,
        private readonly ?EventDispatcher $events = null,
        private readonly bool $hearsShots = true,
        private readonly int $sightEveryTicks = 1,
    ) {
        if ($sightEveryTicks < 1) {
            throw new \InvalidArgumentException('AwarenessSystem: sightEveryTicks is at least 1.');
        }
        $this->raycaster = $raycaster ?? new Raycaster3D();
    }

    public function update(World $world, float $dt): void
    {
        $this->tick++;

        /** @var array<int, array{Team, Vec3}> $bodies */
        $bodies = [];
        foreach ($world->query(Health::class, Transform3D::class) as $entity) {
            $health = $entity->get(Health::class);
            if (!$health->dead) {
                $bodies[$entity->id] = [$health->team, $entity->get(Transform3D::class)->position];
            }
        }
        ksort($bodies);
        $noises = $this->noises?->take() ?? [];
        if ($this->hearsShots) {
            $noises = [...$noises, ...$this->shots($world)];
        }

        $watchers = [];
        foreach ($world->query(Awareness::class, Health::class, Transform3D::class) as $entity) {
            if (!$entity->get(Health::class)->dead) {
                $watchers[$entity->id] = [
                    $entity->get(Awareness::class),
                    $entity->get(Health::class),
                    $entity->get(Transform3D::class),
                ];
            }
        }
        ksort($watchers);

        /** @var array<int, AwarenessState> $before */
        $before = [];
        /** @var list<array{int, Team, Vec3, float, Vec3, bool}> $calls caller, team, from, radius, known, first alarm */
        $calls = [];
        foreach ($watchers as $id => [$awareness, $health, $transform]) {
            $before[$id] = $awareness->state;
            $this->sense($world, $id, $awareness, $health, $transform, $bodies, $noises, $dt);
            $known = $awareness->lastKnownPosition;
            if ($awareness->callRadius > 0.0 && $awareness->state === AwarenessState::Alerted && $known !== null) {
                $first = $before[$id] !== AwarenessState::Alerted;
                // Only what was noticed first hand is called out; a call is not passed on.
                if ($awareness->sinceContact === 0.0) {
                    $calls[] = [$id, $health->team, $transform->position, $awareness->callRadius, $known, $first];
                }
            }
        }

        foreach ($watchers as $id => [$awareness, $health, $transform]) {
            if ($awareness->seesTarget || $awareness->sinceContact === 0.0 && $awareness->state === AwarenessState::Alerted) {
                continue;
            }
            $best = null;
            $bestDistance = INF;
            foreach ($calls as [$caller, $team, $from, $radius, $known, $first]) {
                $distance = $transform->position->distanceSquaredTo($from);
                // Somebody already on the alarm takes updates; everybody else only the alarm itself.
                if ($caller !== $id && $team === $health->team && $distance <= $radius * $radius
                    && ($first || $awareness->isAlarmed()) && $distance < $bestDistance) {
                    $best = $known;
                    $bestDistance = $distance;
                }
            }
            if ($best !== null) {
                $awareness->lastKnownPosition = $best;
                $awareness->sinceContact = 0.0;
                $awareness->suspicion = 1.0;
                $awareness->state = AwarenessState::Alerted;
            }
        }

        if ($this->events === null) {
            return;
        }
        foreach ($watchers as $id => [$awareness]) {
            if ($awareness->state !== $before[$id]) {
                $this->events->dispatch(new AwarenessChanged($id, $before[$id], $awareness->state, $awareness->lastKnownPosition));
            }
        }
    }

    /**
     * What one watcher notices itself in this update.
     *
     * @param array<int, array{Team, Vec3}> $bodies
     * @param list<Noise> $noises
     */
    private function sense(
        World $world,
        int $id,
        Awareness $awareness,
        Health $health,
        Transform3D $transform,
        array $bodies,
        array $noises,
        float $dt,
    ): void {
        $position = $transform->position;
        $contact = false;
        $alarm = false;

        // A hit an armor held back completely is a hit all the same.
        $armorHits = $world->tryGetComponent($id, Armor::class)->hits ?? 0;
        $hurt = $awareness->knownHp !== null
            && ($health->hp < $awareness->knownHp || $armorHits > $awareness->knownArmorHits);
        $awareness->knownHp = $health->hp;
        $awareness->knownArmorHits = $armorHits;

        $looks = ($this->tick + $id) % $this->sightEveryTicks === 0;
        if ($looks) {
            $seen = $this->look($world, $awareness, $health->team, $transform, $bodies);
            $awareness->seesTarget = $seen !== null;
            if ($seen !== null) {
                [$targetId, $target, $distance, $close] = $seen;
                $rate = $awareness->sightRange > 0.0
                    ? $awareness->nearGain + ($awareness->farGain - $awareness->nearGain) * min(1.0, $distance / $awareness->sightRange)
                    : $awareness->nearGain;
                // Somebody already on the alarm needs no second look.
                $awareness->suspicion = $close || $awareness->isAlarmed()
                    ? 1.0
                    : min(1.0, $awareness->suspicion + $rate * $dt * $this->sightEveryTicks);
                $awareness->targetId = $targetId;
                $awareness->lastKnownPosition = $target;
                $contact = true;
            }
        } elseif ($awareness->seesTarget) {
            // Between two looks the contact holds.
            $contact = true;
        }

        foreach ($noises as $noise) {
            if ($noise->team === $health->team) {
                continue;
            }
            $reach = $noise->radius * $awareness->hearing;
            if ($reach <= 0.0 || $position->distanceSquaredTo($noise->position) > $reach * $reach) {
                continue;
            }
            $awareness->suspicion = min(1.0, $awareness->suspicion + $noise->strength);
            if (!$awareness->seesTarget) {
                $awareness->lastKnownPosition = $noise->position;
            }
            $contact = true;
            $alarm = $alarm || $noise->strength >= 1.0;
        }

        if ($hurt) {
            // With no idea where it came from, the place where it hit is what there is to tell and to search.
            $awareness->lastKnownPosition ??= $position;
            $awareness->suspicion = 1.0;
            $contact = true;
            $alarm = true;
        }

        if ($contact) {
            $awareness->sinceContact = 0.0;
        } else {
            $awareness->sinceContact += $dt;
        }

        switch ($awareness->state) {
            case AwarenessState::Unaware:
            case AwarenessState::Suspicious:
                if (!$contact) {
                    $awareness->suspicion = max(0.0, $awareness->suspicion - $awareness->suspicionDecay * $dt);
                }
                if ($awareness->suspicion >= 1.0) {
                    $awareness->state = AwarenessState::Alerted;
                } elseif ($awareness->suspicion >= $awareness->investigateAt) {
                    $awareness->state = AwarenessState::Suspicious;
                } elseif ($awareness->suspicion <= 0.0) {
                    $awareness->state = AwarenessState::Unaware;
                    $awareness->lastKnownPosition = null;
                    $awareness->targetId = null;
                }
                break;
            case AwarenessState::Alerted:
                if (!$contact && $awareness->sinceContact >= $awareness->loseSightAfter) {
                    $awareness->state = AwarenessState::Searching;
                }
                break;
            case AwarenessState::Searching:
                if ($awareness->seesTarget || $alarm) {
                    $awareness->state = AwarenessState::Alerted;
                } elseif ($awareness->forgetAfter > 0.0 && $awareness->sinceContact >= $awareness->forgetAfter) {
                    $awareness->state = AwarenessState::Unaware;
                    $awareness->suspicion = 0.0;
                    $awareness->lastKnownPosition = null;
                    $awareness->targetId = null;
                }
                break;
        }
    }

    /**
     * The nearest opponent in view.
     *
     * @param array<int, array{Team, Vec3}> $bodies
     * @return array{int, Vec3, float, bool}|null id, position, distance, within proximity
     */
    private function look(World $world, Awareness $awareness, Team $own, Transform3D $transform, array $bodies): ?array
    {
        $position = $transform->position;
        $eye = new Vec3($position->x, $position->y + $awareness->eyeHeight, $position->z);
        $angle = $awareness->isAlarmed() ? $awareness->alertFieldOfView : $awareness->fieldOfView;
        $minCos = $angle >= 360.0 ? -2.0 : cos(deg2rad($angle * 0.5));
        $forward = $transform->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
        $yaw = atan2($forward->x, $forward->z) - $awareness->yawOffset;
        $fx = sin($yaw);
        $fz = cos($yaw);

        /** @var list<array{float, int, Vec3, bool}> $candidates */
        $candidates = [];
        foreach ($bodies as $id => [$team, $target]) {
            if ($team === $own || $team === Team::Neutral) {
                continue;
            }
            $distance = sqrt($position->distanceSquaredTo($target));
            if ($distance <= $awareness->proximityRange) {
                $candidates[] = [$distance, $id, $target, true];
                continue;
            }
            if ($distance > $awareness->sightRange) {
                continue;
            }
            $dx = $target->x - $position->x;
            $dz = $target->z - $position->z;
            $flat = sqrt($dx * $dx + $dz * $dz);
            if ($flat > 1e-6 && ($dx * $fx + $dz * $fz) / $flat < $minCos) {
                continue;
            }
            $candidates[] = [$distance, $id, $target, false];
        }
        usort($candidates, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        foreach ($candidates as [$distance, $id, $target, $close]) {
            if ($close || !$this->raycaster->segmentBlocked($world, $eye, $target)) {
                return [$id, $target, $distance, $close];
            }
        }

        return null;
    }

    /** @return list<Noise> the shots fired since the last update */
    private function shots(World $world): array
    {
        $noises = [];
        foreach ($world->query(Weapon::class, Health::class, Transform3D::class) as $entity) {
            $weapon = $entity->get(Weapon::class);
            $before = $this->heard[$entity->id] ?? 0;
            $this->heard[$entity->id] = $weapon->shotsFired;
            if ($weapon->shotsFired > $before && $weapon->noiseRadius > 0.0) {
                $noises[] = new Noise(
                    $entity->get(Transform3D::class)->position,
                    $weapon->noiseRadius,
                    1.0,
                    $entity->get(Health::class)->team,
                );
            }
        }

        return $noises;
    }
}
