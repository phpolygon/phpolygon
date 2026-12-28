<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\Awareness;
use PHPolygon\Component\AwarenessState;
use PHPolygon\Component\Health;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\PatrolOrder;
use PHPolygon\Component\Perception;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\WaypointPatrol;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\PatrolPointReached;
use PHPolygon\Event\PatrolsMet;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Rng;
use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;

/**
 * Walks every {@see WaypointPatrol} over its points, alone or in groups, lets patrols meet and hands posts over.
 * It only moves entities that noticed nothing; when that changes it stops the agent once, gives it back its speed
 * and leaves it to the game. Run it after {@see AwarenessSystem}, before the game's behaviour and
 * {@see NavigationSystem}.
 *
 * Way finding is the game's choice: by default the agent walks the straight line
 * ({@see NavMeshAgent::followPath()}); `$walk` replaces that, for example with a request to a
 * {@see \PHPolygon\Navigation\NavPathService} whose answer the game passes to the agent. It is asked again while
 * the entity is not under way. Deterministic.
 */
class WaypointPatrolSystem extends AbstractSystem
{
    /** Seconds before a way is asked for again. */
    private const float ASK_AGAIN = 1.0;

    /**
     * @param (\Closure(Entity, Vec3): void)|null $walk takes the entity to the point
     * @param NavGrid|null $grid keeps formation places off walls
     */
    public function __construct(
        private readonly ?\Closure $walk = null,
        private readonly ?NavGrid $grid = null,
        private readonly ?EventDispatcher $events = null,
    ) {}

    public function update(World $world, float $dt): void
    {
        /** @var array<string, list<Entity>> $units group or own id => members on the round */
        $units = [];
        $entities = [];
        foreach ($world->query(WaypointPatrol::class, NavMeshAgent::class, Transform3D::class) as $entity) {
            $entities[$entity->id] = $entity;
        }
        ksort($entities);
        /** @var array<string, list<Entity>> $groups group => everybody in it, the busy and the dead too */
        $groups = [];
        foreach ($entities as $entity) {
            $patrol = $entity->get(WaypointPatrol::class);
            if ($patrol->group !== '') {
                $groups[$patrol->group][] = $entity;
            }
            $health = $entity->tryGet(Health::class);
            if ($health instanceof Health && $health->dead) {
                continue;
            }
            if ($this->isBusy($entity, $patrol)) {
                $this->release($entity->get(NavMeshAgent::class), $patrol);
                continue;
            }
            $units[$patrol->group === '' ? '#' . $entity->id : 'g:' . $patrol->group][] = $entity;
        }

        /** @var array<string, list<list<Entity>>> $waiting meeting name => units standing there, not met yet */
        $waiting = [];
        /** @var array<string, WaypointPatrol> $led group => the patrol that led it this tick */
        $led = [];
        foreach ($units as $members) {
            usort($members, static fn(Entity $a, Entity $b): int
                => [$a->get(WaypointPatrol::class)->slot, $a->id] <=> [$b->get(WaypointPatrol::class)->slot, $b->id]);
            $route = $members[0]->get(WaypointPatrol::class);
            if ($route->pointCount() === 0) {
                foreach ($groups[$route->group] ?? [] as $other) {
                    if ($other->get(WaypointPatrol::class)->pointCount() > 0) {
                        $this->handOver($other->get(WaypointPatrol::class), $route);
                        break;
                    }
                }
            }
            if ($route->pointCount() === 0) {
                continue;
            }
            if ($route->group !== '') {
                $led[$route->group] = $route;
            }
            $meeting = $this->advance($members, $route, $dt);
            if ($meeting !== '') {
                $waiting[$meeting][] = $members;
            }
        }

        foreach ($waiting as $name => $standing) {
            for ($i = 0; $i + 1 < count($standing); $i += 2) {
                $this->meet((string) $name, $standing[$i], $standing[$i + 1]);
            }
        }

        // Everybody of a group carries its route, so whoever leads next takes over where it is.
        foreach ($led as $group => $route) {
            foreach ($groups[$group] as $member) {
                $patrol = $member->get(WaypointPatrol::class);
                if ($patrol !== $route) {
                    $this->handOver($route, $patrol);
                }
            }
        }
    }

    /** Copy a route and how far it got from one member of a group to another. */
    private function handOver(WaypointPatrol $from, WaypointPatrol $to): void
    {
        $to->points = $from->points;
        $to->waits = $from->waits;
        $to->meetings = $from->meetings;
        $to->mode = $from->mode;
        $to->seed = $from->seed;
        $to->index = $from->index;
        $to->direction = $from->direction;
        $to->choices = $from->choices;
        $to->waitLeft = $from->waitLeft;
        $to->meetLeft = $from->meetLeft;
        $to->meetWaited = $from->meetWaited;
        $to->regroupTime = $from->regroupTime;
    }

    private function isBusy(Entity $entity, WaypointPatrol $patrol): bool
    {
        if ($patrol->paused) {
            return true;
        }
        $awareness = $entity->tryGet(Awareness::class);
        if ($awareness instanceof Awareness) {
            return $awareness->state !== AwarenessState::Unaware;
        }
        $perception = $entity->tryGet(Perception::class);

        return $perception instanceof Perception && $perception->alerted;
    }

    /** Let go of an entity: drop the leg once and put its speed back. */
    private function release(NavMeshAgent $agent, WaypointPatrol $patrol): void
    {
        if (!$patrol->walking && $patrol->agentSpeed === null) {
            return;
        }
        $agent->stop();
        if ($patrol->agentSpeed !== null) {
            $agent->speed = $patrol->agentSpeed;
            $patrol->agentSpeed = null;
        }
        $patrol->walking = false;
        $patrol->askAgainIn = 0.0;
    }

    /**
     * Move one unit on. Returns the name of the meeting it is standing at and waiting for, else ''.
     *
     * @param list<Entity> $members
     */
    private function advance(array $members, WaypointPatrol $route, float $dt): string
    {
        $index = min($route->index, $route->pointCount() - 1);
        $point = $this->point($route, $index);
        $places = $this->places($members, $route, $point, $index);

        // While two patrols stand together nobody walks, even if the post already changed hands.
        $together = $route->meetLeft >= 0.0;
        $there = $together ? count($members) : 0;
        foreach ($together ? [] : $members as $i => $member) {
            $agent = $member->get(NavMeshAgent::class);
            $patrol = $member->get(WaypointPatrol::class);
            $position = $member->get(Transform3D::class)->position;
            $place = $places[$i];
            $distance = hypot($place->x - $position->x, $place->z - $position->z);
            $reach = max($patrol->arriveRadius, $agent->stoppingDistance + 0.05);
            // Once there it stays there, unless it was pushed well away.
            if ($distance <= $reach || ($route->waitLeft >= 0.0 && $distance <= $reach * 2.0)) {
                $there++;
                if (!$patrol->walking || !$agent->hasPath || $agent->arrived) {
                    if ($route->waitLeft >= 0.0) {
                        $this->faceTogether($member, $members);
                    }
                }
                continue;
            }
            $patrol->askAgainIn -= $dt;
            if ($patrol->walking && $agent->hasPath && !$agent->arrived) {
                continue;
            }
            if ($patrol->walking && $patrol->askAgainIn > 0.0) {
                continue;
            }
            $patrol->agentSpeed ??= $agent->speed;
            if ($patrol->speed > 0.0) {
                $agent->speed = $patrol->speed;
            }
            $patrol->walking = true;
            $patrol->askAgainIn = self::ASK_AGAIN;
            if ($this->walk !== null) {
                ($this->walk)($member, $place);
            } else {
                $agent->followPath([$position, $place]);
            }
        }

        if ($route->waitLeft < 0.0) {
            if ($there > 0 && $there < count($members)) {
                $route->regroupTime += $dt;
            }
            $late = $route->regroupAfter > 0.0 && $route->regroupTime >= $route->regroupAfter;
            if ($there < count($members) && !$late) {
                return '';
            }
            $route->waitLeft = max(0.0, $route->waits[$index] ?? 0.0);
            $route->regroupTime = 0.0;
            $this->events?->dispatch(new PatrolPointReached($members[0]->id, $index));
        }

        $meeting = $route->meetings[$index] ?? '';
        if ($meeting !== '') {
            if ($route->meetLeft < 0.0) {
                $route->meetWaited += $dt;
                if ($route->meetTimeout <= 0.0 || $route->meetWaited < $route->meetTimeout) {
                    return $meeting;
                }
            } else {
                $route->meetLeft -= $dt;
                if ($route->meetLeft > 0.0) {
                    return '';
                }
            }
        }
        if ($route->waitLeft > 0.0) {
            $route->waitLeft -= $dt;
            if ($route->waitLeft > 0.0) {
                return '';
            }
        }
        $this->next($members, $route);

        return '';
    }

    /**
     * Two units stand at points of one meeting name: keep both there for a while, hand over routes when asked.
     *
     * @param list<Entity> $first
     * @param list<Entity> $second
     */
    private function meet(string $name, array $first, array $second): void
    {
        $a = $first[0]->get(WaypointPatrol::class);
        $b = $second[0]->get(WaypointPatrol::class);
        $seconds = max($a->meetSeconds, $b->meetSeconds);
        $everybody = [...$first, ...$second];
        foreach ([$a, $b] as $route) {
            $route->meetLeft = $seconds;
            $route->meetWaited = 0.0;
        }
        foreach ($everybody as $member) {
            $this->faceTogether($member, $everybody);
        }
        $this->events?->dispatch(new PatrolsMet($name, array_map(static fn(Entity $e): int => $e->id, $everybody)));

        if ($a->swapOnMeeting && $b->swapOnMeeting) {
            // The routes change hands now; both sides stand out the meeting and then leave on the other's route.
            [$a->points, $b->points] = [$b->points, $a->points];
            [$a->waits, $b->waits] = [$b->waits, $a->waits];
            [$a->meetings, $b->meetings] = [$b->meetings, $a->meetings];
            [$a->index, $b->index] = [$b->index, $a->index];
            [$a->direction, $b->direction] = [$b->direction, $a->direction];
            [$a->mode, $b->mode] = [$b->mode, $a->mode];
        }
    }

    /**
     * The point after the current one.
     *
     * @param list<Entity> $members
     */
    private function next(array $members, WaypointPatrol $route): void
    {
        $count = $route->pointCount();
        if ($count > 1) {
            switch ($route->mode) {
                case PatrolOrder::Loop:
                    $route->index = ($route->index + 1) % $count;
                    break;
                case PatrolOrder::PingPong:
                    if ($route->index + $route->direction < 0 || $route->index + $route->direction >= $count) {
                        $route->direction = -$route->direction;
                    }
                    $route->index += $route->direction;
                    break;
                case PatrolOrder::Random:
                    $rng = (new Rng($route->seed))->derive(++$route->choices);
                    $route->index = ($route->index + 1 + $rng->int(0, $count - 2)) % $count;
                    break;
            }
        }
        $route->waitLeft = -1.0;
        $route->meetLeft = -1.0;
        $route->meetWaited = 0.0;
        $route->regroupTime = 0.0;
        foreach ($members as $member) {
            $member->get(WaypointPatrol::class)->walking = false;
        }
    }

    /**
     * Where each member stands: the leader on the point, the others in a wedge behind it, seen along the leg.
     *
     * @param list<Entity> $members
     * @return list<Vec3>
     */
    private function places(array $members, WaypointPatrol $route, Vec3 $point, int $index): array
    {
        $count = $route->pointCount();
        $from = $count > 1
            ? $this->point($route, ($index - ($route->mode === PatrolOrder::PingPong ? $route->direction : 1) + $count) % $count)
            : $point;
        $dx = $point->x - $from->x;
        $dz = $point->z - $from->z;
        $length = hypot($dx, $dz);
        [$dx, $dz] = $length > 1e-6 ? [$dx / $length, $dz / $length] : [0.0, 1.0];

        $places = [];
        foreach ($members as $rank => $member) {
            if ($rank === 0) {
                $places[] = $point;
                continue;
            }
            $spacing = $member->get(WaypointPatrol::class)->spacing;
            $row = intdiv($rank + 1, 2);
            $side = ($rank % 2 === 1 ? 1.0 : -1.0) * $row * $spacing;
            $back = $row * $spacing * 0.5;
            $place = new Vec3($point->x + $dz * $side - $dx * $back, $point->y, $point->z - $dx * $side - $dz * $back);
            if ($this->grid !== null && (!$this->grid->isWalkable($place) || !$this->grid->lineWalkable($point, $place))) {
                $place = $point;
            }
            $places[] = $place;
        }

        return $places;
    }

    /**
     * Turn a standing walker toward the others.
     *
     * @param list<Entity> $others
     */
    private function faceTogether(Entity $member, array $others): void
    {
        if (count($others) < 2) {
            return;
        }
        $x = $z = 0.0;
        foreach ($others as $other) {
            $position = $other->get(Transform3D::class)->position;
            $x += $position->x;
            $z += $position->z;
        }
        $transform = $member->get(Transform3D::class);
        $dx = $x / count($others) - $transform->position->x;
        $dz = $z / count($others) - $transform->position->z;
        if ($dx * $dx + $dz * $dz < 1e-4) {
            return;
        }
        $agent = $member->get(NavMeshAgent::class);
        $agent->yaw = atan2($dx, $dz);
        $transform->rotation = Quaternion::fromEuler(0.0, $agent->yaw + $agent->yawOffset, 0.0);
    }

    private function point(WaypointPatrol $patrol, int $index): Vec3
    {
        return new Vec3($patrol->points[$index * 3], $patrol->points[$index * 3 + 1], $patrol->points[$index * 3 + 2]);
    }
}
