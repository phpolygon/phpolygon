<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\BodyType;
use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\GateActivator;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\RigidBody3D;
use PHPolygon\Component\RollerShutter;
use PHPolygon\Component\RouteFollower;
use PHPolygon\Component\RouteObstacle;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\TransportItem;
use PHPolygon\Component\TransportRun;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\RouteBlocked;
use PHPolygon\Event\RouteCleared;
use PHPolygon\Event\RouteStopReached;
use PHPolygon\Event\TransportDelivered;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Motion\MotionTime;
use PHPolygon\Motion\MotionView;
use PHPolygon\Motion\SignalSource;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Transport\MotionPlan;
use PHPolygon\Transport\RouteEnd;
use PHPolygon\Transport\RouteSample;
use PHPolygon\Transport\TransportPlace;
use PHPolygon\Transport\TransportState;

/**
 * Moves every {@see RouteFollower} (and runs its {@see TransportRun}).
 *
 * Register it before {@see SignalMotionSystem} (wheels read the distance), before
 * {@see RollerShutterSystem} (which then sees this tick's positions and holds), before
 * Physics3DSystem and Transform3DSystem.
 *
 * **In the way** are: characters ({@see CharacterController3D}), {@see GateActivator}s,
 * {@see RouteObstacle}s, other followers, dynamic rigid bodies with a box collider and the
 * curtains of {@see RollerShutter}s. A follower sweeps its footprint along the route ahead
 * and only advances as far as that sweep is clear, so it stands still rather than move
 * into anything. What already touches its rear half is left behind, not waited for, and
 * neither is its crew ({@see RouteFollower::addCrew()}).
 * Dormant entities are neither moved nor seen.
 *
 * **Gates.** A shutter the footprint is about to reach is held open
 * ({@see RollerShutter::hold()}) until the follower is through its clearance.
 *
 * **Far.** A follower beyond {@see RouteFollower::$maxDistance} from the camera or in the
 * Far tier runs exactly the same steps and keeps its position, but its meshes are hidden
 * and its cargo is not placed. It is the distance alone, never the frustum: a follower
 * just off screen still casts its shadow.
 *
 * Followers are processed in entity id order: the same steps from the same state give the
 * same result.
 */
class RouteFollowerSystem extends AbstractSystem
{
    /** Resolution of the sweep along the route (m); a follower stops at most this much early. */
    private const float STEP = 0.1;

    /** A body has to reach this far (m) above the route point to count: floors are not in the way. */
    private const float HEIGHT_SLACK = 0.05;

    public float $timeScale = 1.0;

    private MotionView $view;

    /** @var array<int, array<int, true>> follower id => ids of the gates it holds open */
    private array $held = [];

    /**
     * @param (\Closure(int, int, World): bool)|null $blocksFor (body or gate id, follower id, world); false = not in this follower's way
     */
    public function __construct(
        private readonly ?EventDispatcher $events = null,
        private readonly ?\Closure $blocksFor = null,
        private readonly ?RenderCommandList $commandList = null,
    ) {
        $this->view = new MotionView();
    }

    public function view(): MotionView
    {
        return $this->view;
    }

    public function render(World $world): void
    {
        if ($this->commandList !== null) {
            $this->view->capture($this->commandList);
        }
    }

    public function onWorldClear(World $world): void
    {
        $this->view->clear();
        $this->held = [];
    }

    public function update(World $world, float $dt): void
    {
        $dt = max(0.0, $dt * $this->timeScale);
        $ids = array_keys($world->componentPool(RouteFollower::class));
        sort($ids);
        foreach (array_keys($this->held) as $id) {
            if (!in_array($id, $ids, true)) {
                $this->holdGates($world, $id, []);
            }
        }
        if ($ids === []) {
            return;
        }

        $bodies = $this->bodies($world);
        $gates = $this->gates($world);
        /** @var list<object> $events dispatched when the world is consistent */
        $events = [];
        foreach ($ids as $id) {
            $follower = $world->tryGetComponent($id, RouteFollower::class);
            $transform = $world->tryGetComponent($id, Transform3D::class);
            if ($follower instanceof RouteFollower && $transform instanceof Transform3D) {
                $this->updateFollower($world, $id, $follower, $transform, $dt, $bodies, $gates, $events);
            }
        }
        foreach ($events as $event) {
            $this->events?->dispatch($event);
        }
    }

    /**
     * @param array<int, array{x: float, z: float, bottom: float, top: float, radius: float, ux: float, uz: float, hu: float, hv: float}> $bodies
     * @param array<int, array{x: float, z: float, floor: float, height: float, lift: float, ux: float, uz: float, halfWidth: float, halfDepth: float, clearance: float}> $gates
     * @param list<object> $events
     */
    private function updateFollower(
        World $world,
        int $id,
        RouteFollower $follower,
        Transform3D $transform,
        float $dt,
        array &$bodies,
        array $gates,
        array &$events,
    ): void {
        $run = $world->tryGetComponent($id, TransportRun::class);
        $run = $run instanceof TransportRun ? $run : null;
        if ($run !== null && $run->requestedTier !== null && $follower->clock === 0.0) {
            $run->tier = $run->requestedTier;
            $run->requestedTier = null;
        }
        $this->forgetGoneCrew($world, $follower);
        $length = $follower->path()->length();
        $cycle = $run?->cycle($length);
        $plan = $cycle ?? $follower->timetable();

        $clockBefore = $follower->clock;
        $before = $plan->sample($clockBefore);
        $deliveredBefore = $run === null || $cycle === null ? 0 : $run->deliveredBefore + $cycle->state($clockBefore)->delivered;

        $sample = $before;
        $left = $this->running($world, $id, $follower) ? $dt : 0.0;
        // Loading and waiting go on whatever stands in the way.
        if ($left > 0.0 && $sample->isDwelling()) {
            $use = min($left, $sample->dwellLeft);
            $follower->clock += $use;
            $left -= $use;
            $sample = $plan->sample($follower->clock);
        }

        $blockedBefore = $follower->blockedBy;
        $driving = !$sample->isDwelling() && !$sample->finished;
        $horizon = max($follower->slowDistance, $plan->maxSpeed() * $dt) + self::STEP;
        $reach = $driving ? min($horizon, $sample->toNextStop) : 0.0;
        [$nearBodies, $nearGates] = $this->nearby($follower, $sample, $reach, $bodies, $gates);
        // Nothing in reach: no need to walk the route ahead.
        $poses = $nearBodies === [] && $nearGates === [] ? [] : $this->sweep($follower, $sample, $reach);

        if ($follower->holdGates) {
            $this->holdGates($world, $id, $this->gatesAhead($world, $id, $follower, $poses, $nearGates));
        } elseif (isset($this->held[$id])) {
            $this->holdGates($world, $id, []);
        }

        if ($left > 0.0 && $driving) {
            [$free, $blocker] = $this->clearRun($world, $id, $follower, $poses, $nearBodies, $nearGates);
            if ($free <= 0.0) {
                $follower->drive = 0.0;
                $follower->blockedBy = $blocker;
            } else {
                $follower->blockedBy = 0;
                $rate = MotionTime::drive($follower->drive, true, $follower->restartRamp, 0.0, $left);
                // No need to slow down for something behind the next stop.
                if ($free < $sample->toNextStop && $follower->slowDistance > 0.0) {
                    $rate = min($rate, $free / $follower->slowDistance);
                }
                // Speeding up again is ramped from wherever it had slowed to.
                $follower->drive = $rate;
                $step = min($left * $rate, $sample->secondsToLegEnd);
                if ($free < INF && $plan->maxSpeed() > 0.0) {
                    $step = min($step, $free / $plan->maxSpeed());
                }
                $follower->clock += $step;
                $sample = $plan->sample($follower->clock);
            }
        } elseif (!$driving) {
            $follower->blockedBy = 0;
        }

        if ($run !== null && $cycle !== null && $run->requestedTier !== null) {
            $trip = $cycle->tripAt($follower->clock);
            if ($trip > $cycle->tripAt($clockBefore)) {
                $run->deliveredBefore += $cycle->deliveredBefore($trip);
                $run->travelBefore += $cycle->travelBefore($trip);
                $follower->clock = max(0.0, $follower->clock - $cycle->tripStart($trip));
                $run->tier = $run->requestedTier;
                $run->requestedTier = null;
                $cycle = $run->cycle($length);
                $plan = $cycle;
                $sample = $plan->sample($follower->clock);
            }
        }

        $follower->sample = $sample;
        $follower->wheelTravel = $follower->reverseOnReturn && ($run !== null || $follower->end !== RouteEnd::Loop)
            ? $sample->distance
            : ($run->travelBefore ?? 0.0) + $sample->travel;

        [$point, $rotation] = $this->pose($follower, $sample);
        $this->place($transform, $point, $rotation);
        // Whoever comes next in this tick sees where this one is now.
        $bodies[$id] = $this->footprint($follower, $sample);

        $this->show($world, $id, $follower, $run, $point);

        if ($run !== null && $cycle !== null) {
            $run->state = $cycle->state($follower->clock);
            $delivered = $run->delivered();
            if ($delivered > $deliveredBefore) {
                $events[] = new TransportDelivered($id, $delivered - $deliveredBefore, $delivered);
            }
            if (!$follower->far) {
                $this->placeCargo($world, $id, $run, $run->state, $point, $rotation);
            }
        }

        if ($sample->stopIndex !== null && $sample->stopIndex !== $before->stopIndex) {
            $events[] = new RouteStopReached($id, $sample->stopIndex);
        }
        if ($follower->blockedBy !== 0 && $blockedBefore === 0) {
            $events[] = new RouteBlocked($id, $follower->blockedBy);
        } elseif ($follower->blockedBy === 0 && $blockedBefore !== 0) {
            $events[] = new RouteCleared($id);
        }
    }

    private function running(World $world, int $id, RouteFollower $follower): bool
    {
        if ($follower->runChannel === '') {
            return true;
        }
        $signals = $world->tryGetComponent(SignalSource::of($world, $id, $follower->source), Signals::class);

        return $signals instanceof Signals && $signals->get($follower->runChannel);
    }

    /**
     * The bodies and gates a sweep of $reach metres could touch at all.
     *
     * @param array<int, array{x: float, z: float, bottom: float, top: float, radius: float, ux: float, uz: float, hu: float, hv: float}> $bodies
     * @param array<int, array{x: float, z: float, floor: float, height: float, lift: float, ux: float, uz: float, halfWidth: float, halfDepth: float, clearance: float}> $gates
     * @return array{0: array<int, array{x: float, z: float, bottom: float, top: float, radius: float, ux: float, uz: float, hu: float, hv: float}>, 1: array<int, array{x: float, z: float, floor: float, height: float, lift: float, ux: float, uz: float, halfWidth: float, halfDepth: float, clearance: float}>}
     */
    private function nearby(RouteFollower $follower, RouteSample $sample, float $reach, array $bodies, array $gates): array
    {
        [$point] = $follower->path()->sample($sample->distance);
        // A straight line is never longer than the route, so nothing in reach is missed.
        $reach += $follower->length + $follower->width + $follower->margin + $follower->sideMargin;
        $nearBodies = [];
        foreach ($follower->avoidObstacles ? $bodies : [] as $bodyId => $body) {
            if (hypot($body['x'] - $point->x, $body['z'] - $point->z) <= $reach + max($body['radius'], hypot($body['hu'], $body['hv']))) {
                $nearBodies[$bodyId] = $body;
            }
        }
        $nearGates = [];
        foreach ($gates as $gateId => $gate) {
            if (hypot($gate['x'] - $point->x, $gate['z'] - $point->z) <= $reach + hypot($gate['halfWidth'], $gate['halfDepth'] + $gate['clearance'])) {
                $nearGates[$gateId] = $gate;
            }
        }

        return [$nearBodies, $nearGates];
    }

    /**
     * The places the follower passes through over the next $reach metres, the current one first.
     *
     * @return list<array{travel: float, x: float, y: float, z: float, ux: float, uz: float}> u = direction of travel
     */
    private function sweep(RouteFollower $follower, RouteSample $sample, float $reach): array
    {
        $path = $follower->path();
        $length = $path->length();
        $sign = $sample->forward ? 1.0 : -1.0;
        $poses = [];
        for ($k = 0; ; $k++) {
            $travel = min($k * self::STEP, $reach);
            $distance = $sample->distance + $sign * $travel;
            if ($follower->end === RouteEnd::Loop && $length > 0.0 && $distance > $length) {
                $distance = fmod($distance, $length);
            }
            [$point, $dir] = $path->sample(max(0.0, min($length, $distance)));
            $flat = hypot($dir->x, $dir->z);
            $poses[] = [
                'travel' => $travel, 'x' => $point->x, 'y' => $point->y, 'z' => $point->z,
                'ux' => $flat > 1e-9 ? $sign * $dir->x / $flat : 0.0,
                'uz' => $flat > 1e-9 ? $sign * $dir->z / $flat : $sign,
            ];
            if ($travel >= $reach) {
                return $poses;
            }
        }
    }

    /**
     * How far along the sweep the follower may go, and what is in the way there.
     *
     * @param list<array{travel: float, x: float, y: float, z: float, ux: float, uz: float}> $poses
     * @param array<int, array{x: float, z: float, bottom: float, top: float, radius: float, ux: float, uz: float, hu: float, hv: float}> $bodies
     * @param array<int, array{x: float, z: float, floor: float, height: float, lift: float, ux: float, uz: float, halfWidth: float, halfDepth: float, clearance: float}> $gates
     * @return array{0: float, 1: int} free metres (INF = the whole sweep), id of the obstacle (0 = none)
     */
    private function clearRun(World $world, int $id, RouteFollower $follower, array $poses, array $bodies, array $gates): array
    {
        if ($poses === []) {
            return [INF, 0];
        }
        $near = [];
        $candidates = $bodies;
        if ($follower->holdGates) {
            foreach ($gates as $gateId => $gate) {
                if ($gate['lift'] < $gate['height'] - 1e-4) {
                    $candidates[$gateId] = [
                        'x' => $gate['x'], 'z' => $gate['z'],
                        'bottom' => $gate['floor'] + $gate['lift'], 'top' => $gate['floor'] + $gate['height'],
                        'radius' => 0.0, 'ux' => $gate['ux'], 'uz' => $gate['uz'],
                        'hu' => $gate['halfWidth'], 'hv' => $gate['halfDepth'],
                    ];
                }
            }
        }
        foreach ($candidates as $bodyId => $body) {
            if ($bodyId === $id
                || $this->belongsTo($world, $bodyId, $id, $follower)
                || ($this->blocksFor !== null && !($this->blocksFor)($bodyId, $id, $world))
            ) {
                continue;
            }
            $near[$bodyId] = $body;
        }
        if ($near === []) {
            return [INF, 0];
        }
        ksort($near);

        $front = $follower->length * 0.5 + $follower->margin;
        $rear = -$follower->length * 0.5;
        $side = $follower->width * 0.5 + $follower->sideMargin;
        // What touches the rear half only is being left behind.
        foreach ($near as $bodyId => $body) {
            if (!$this->overlaps($poses[0], 0.0, $front, $side, $follower->height, $body)
                && $this->overlaps($poses[0], $rear, 0.0, $side, $follower->height, $body)) {
                unset($near[$bodyId]);
            }
        }

        $clear = 0.0;
        foreach ($poses as $k => $pose) {
            foreach ($near as $bodyId => $body) {
                if ($this->overlaps($pose, $k === 0 ? 0.0 : $rear, $front, $side, $follower->height, $body)) {
                    return [$clear, $bodyId];
                }
            }
            $clear = $pose['travel'];
        }

        return [INF, 0];
    }

    /**
     * Whether the footprint from $from to $to along the travel direction touches a body.
     *
     * @param array{travel: float, x: float, y: float, z: float, ux: float, uz: float} $pose
     * @param array{x: float, z: float, bottom: float, top: float, radius: float, ux: float, uz: float, hu: float, hv: float} $body
     */
    private function overlaps(array $pose, float $from, float $to, float $side, float $height, array $body): bool
    {
        if ($body['top'] <= $pose['y'] + self::HEIGHT_SLACK || $body['bottom'] >= $pose['y'] + $height) {
            return false;
        }
        $ux = $pose['ux'];
        $uz = $pose['uz'];
        $half = ($to - $from) * 0.5;
        $mid = ($to + $from) * 0.5;
        $dx = $body['x'] - ($pose['x'] + $ux * $mid);
        $dz = $body['z'] - ($pose['z'] + $uz * $mid);
        $along = $dx * $ux + $dz * $uz;
        $across = $dz * $ux - $dx * $uz;

        if ($body['radius'] > 0.0) {
            $ox = max(0.0, abs($along) - $half);
            $oz = max(0.0, abs($across) - $side);

            return $ox * $ox + $oz * $oz < $body['radius'] * $body['radius'];
        }

        // Separating axes of the two boxes: the body's own axis u and its normal v.
        $cos = abs($body['ux'] * $ux + $body['uz'] * $uz);
        $sin = abs($body['uz'] * $ux - $body['ux'] * $uz);
        $bodyAlong = $dx * $body['ux'] + $dz * $body['uz'];
        $bodyAcross = $dz * $body['ux'] - $dx * $body['uz'];

        return abs($along) < $half + $cos * $body['hu'] + $sin * $body['hv']
            && abs($across) < $side + $sin * $body['hu'] + $cos * $body['hv']
            && abs($bodyAlong) < $body['hu'] + $cos * $half + $sin * $side
            && abs($bodyAcross) < $body['hv'] + $sin * $half + $cos * $side;
    }

    /**
     * The gates whose clearance the footprint is in or about to enter.
     *
     * @param list<array{travel: float, x: float, y: float, z: float, ux: float, uz: float}> $poses
     * @param array<int, array{x: float, z: float, floor: float, height: float, lift: float, ux: float, uz: float, halfWidth: float, halfDepth: float, clearance: float}> $gates
     * @return array<int, true>
     */
    private function gatesAhead(World $world, int $id, RouteFollower $follower, array $poses, array $gates): array
    {
        $ahead = [];
        $half = $follower->length * 0.5;
        $side = $follower->width * 0.5 + $follower->sideMargin;
        foreach ($gates as $gateId => $gate) {
            if ($this->blocksFor !== null && !($this->blocksFor)($gateId, $id, $world)) {
                continue;
            }
            $zone = [
                'x' => $gate['x'], 'z' => $gate['z'],
                'bottom' => $gate['floor'], 'top' => $gate['floor'] + $gate['height'],
                'radius' => 0.0, 'ux' => $gate['ux'], 'uz' => $gate['uz'],
                'hu' => $gate['halfWidth'], 'hv' => $gate['halfDepth'] + $gate['clearance'],
            ];
            foreach ($poses as $pose) {
                if ($this->overlaps($pose, -$half, $half + $follower->margin, $side, $follower->height, $zone)) {
                    $ahead[$gateId] = true;
                    break;
                }
            }
        }

        return $ahead;
    }

    /** @param array<int, true> $gates the gates this follower needs open from now on */
    private function holdGates(World $world, int $id, array $gates): void
    {
        $reason = 'route:' . $id;
        foreach ($this->held[$id] ?? [] as $gateId => $_) {
            if (!isset($gates[$gateId])) {
                $shutter = $world->isAlive($gateId) ? $world->tryGetComponent($gateId, RollerShutter::class) : null;
                if ($shutter instanceof RollerShutter) {
                    $shutter->release($reason);
                }
            }
        }
        foreach ($gates as $gateId => $_) {
            $shutter = $world->tryGetComponent($gateId, RollerShutter::class);
            if ($shutter instanceof RollerShutter) {
                $shutter->hold($reason);
            }
        }
        if ($gates === []) {
            unset($this->held[$id]);
        } else {
            $this->held[$id] = $gates;
        }
    }

    /** Whether $bodyId is $carrierId's cargo, driver or other child, or one of its crew or theirs. */
    private function belongsTo(World $world, int $bodyId, int $carrierId, RouteFollower $follower): bool
    {
        if (in_array($bodyId, $follower->crew, true)) {
            return true;
        }
        $transform = $world->tryGetComponent($bodyId, Transform3D::class);
        while ($transform instanceof Transform3D && $transform->parentEntityId !== null) {
            if ($transform->parentEntityId === $carrierId || in_array($transform->parentEntityId, $follower->crew, true)) {
                return true;
            }
            $transform = $world->tryGetComponent($transform->parentEntityId, Transform3D::class);
        }

        return false;
    }

    /**
     * Entity ids are reused: a crew member that is gone must not pass its place in the crew to
     * whoever gets its id next, who would then be driven into.
     */
    private function forgetGoneCrew(World $world, RouteFollower $follower): void
    {
        foreach ($follower->crew as $member) {
            $transform = $world->tryGetComponent($member, Transform3D::class);
            $known = $follower->crewSeen[$member] ?? null;
            if (!$world->isAlive($member) || ($known !== null && $known !== $transform)) {
                $follower->removeCrew($member);
            } elseif ($transform instanceof Transform3D) {
                $follower->crewSeen[$member] = $transform;
            }
        }
    }

    /** @return array{0: Vec3, 1: Quaternion} */
    private function pose(RouteFollower $follower, RouteSample $sample): array
    {
        [$point, $dir] = $follower->path()->sample($sample->distance);
        $yaw = atan2($dir->x, $dir->z) + $follower->yawOffset;
        if (!$sample->forward && !$follower->reverseOnReturn) {
            $yaw += M_PI;
        }

        return [$point, Quaternion::fromEuler(0.0, $yaw, 0.0)];
    }

    private function place(Transform3D $transform, Vec3 $point, Quaternion $rotation): void
    {
        $p = $transform->position;
        $q = $transform->rotation;
        if ($p->x === $point->x && $p->y === $point->y && $p->z === $point->z
            && $q->x === $rotation->x && $q->y === $rotation->y && $q->z === $rotation->z && $q->w === $rotation->w
        ) {
            return;
        }
        $transform->position = $point;
        $transform->rotation = $rotation;
        // Physics of this tick collides with where the follower is now.
        $transform->worldMatrix = $transform->getLocalMatrix();
    }

    /** Hide the meshes of a follower that is far, bring them back when it is near again. */
    private function show(World $world, int $id, RouteFollower $follower, ?TransportRun $run, Vec3 $point): void
    {
        $eye = $this->view->eye();
        $far = $world->isFar($id)
            || ($follower->maxDistance > 0.0 && $eye !== null
                && $point->distanceSquaredTo($eye) > $follower->maxDistance * $follower->maxDistance);
        if ($far && !$follower->far && $follower->hideWhenFar) {
            $this->hide($world, $id, $follower);
        } elseif (!$far && $follower->hiddenMeshes !== []) {
            foreach ($follower->hiddenMeshes as $meshEntity) {
                $mesh = $world->isAlive($meshEntity) ? $world->tryGetComponent($meshEntity, MeshRenderer::class) : null;
                if ($mesh instanceof MeshRenderer) {
                    $mesh->visible = true;
                }
            }
            $follower->hiddenMeshes = [];
            if ($run !== null) {
                $run->shown = [];
            }
        }
        $follower->far = $far;
    }

    private function hide(World $world, int $entityId, RouteFollower $follower): void
    {
        $mesh = $world->tryGetComponent($entityId, MeshRenderer::class);
        if ($mesh instanceof MeshRenderer && $mesh->visible) {
            $mesh->visible = false;
            $follower->hiddenMeshes[] = $entityId;
        }
        foreach ($world->tryGetComponent($entityId, Transform3D::class)->childEntityIds ?? [] as $child) {
            $this->hide($world, $child, $follower);
        }
    }

    private function placeCargo(World $world, int $carrierId, TransportRun $run, TransportState $state, Vec3 $point, Quaternion $rotation): void
    {
        $items = $run->items;
        if ($items === []) {
            foreach ($world->tryGetComponent($carrierId, Transform3D::class)->childEntityIds ?? [] as $child) {
                if ($world->hasComponent($child, TransportItem::class)) {
                    $items[] = $child;
                }
            }
        }

        foreach ($items as $slot => $item) {
            $transform = $world->tryGetComponent($item, Transform3D::class);
            if (!$transform instanceof Transform3D) {
                continue;
            }
            $local = self::slot($run->carrierSlots, $slot);
            $carried = $local === null ? null : $point->add($rotation->rotateVec3($local));
            $stacked = $state->stackSlotOf($slot);
            $source = self::slot($run->sourceSlots, $stacked);
            $destination = self::slot($run->destinationSlots, $stacked);
            $target = match ($state->placeOf($slot)) {
                TransportPlace::Source => $source,
                TransportPlace::Carrier => $carried,
                TransportPlace::Destination => $destination,
                TransportPlace::Loading => self::handled($source ?? $carried, $carried, $state->handlingProgress, $run->arcHeight),
                TransportPlace::Unloading => self::handled($carried, $destination ?? $carried, $state->handlingProgress, $run->arcHeight),
                TransportPlace::None => null,
            };

            $visible = $target !== null;
            if (($run->shown[$item] ?? null) !== $visible) {
                $run->shown[$item] = $visible;
                SignalMotionSystem::setVisible($world, $item, $visible);
            }
            if ($target === null) {
                continue;
            }
            if ($transform->parentEntityId === $carrierId) {
                // A carried item does not move on its carrier, so it is not written while driving.
                $target = $state->placeOf($slot) === TransportPlace::Carrier && $local !== null
                    ? $local
                    : $rotation->conjugate()->rotateVec3($target->sub($point));
            }
            $p = $transform->position;
            if ($p->x !== $target->x || $p->y !== $target->y || $p->z !== $target->z) {
                $transform->position = $target;
            }
        }
    }

    /** @param array<int, float> $flat */
    private static function slot(array $flat, int $index): ?Vec3
    {
        $i = $index * 3;

        return isset($flat[$i + 2]) ? new Vec3($flat[$i], $flat[$i + 1], $flat[$i + 2]) : null;
    }

    private static function handled(?Vec3 $from, ?Vec3 $to, float $progress, float $arc): ?Vec3
    {
        if ($from === null || $to === null) {
            return null;
        }
        $at = $from->lerp($to, $progress);

        return new Vec3($at->x, $at->y + sin(M_PI * $progress) * $arc, $at->z);
    }

    /**
     * The footprint of a follower as a body in another follower's way.
     *
     * @return array{x: float, z: float, bottom: float, top: float, radius: float, ux: float, uz: float, hu: float, hv: float}
     */
    private function footprint(RouteFollower $follower, RouteSample $sample): array
    {
        [$point, $dir] = $follower->path()->sample($sample->distance);
        $flat = hypot($dir->x, $dir->z);

        return [
            'x' => $point->x, 'z' => $point->z, 'bottom' => $point->y, 'top' => $point->y + $follower->height,
            'radius' => 0.0,
            'ux' => $flat > 1e-9 ? $dir->x / $flat : 0.0,
            'uz' => $flat > 1e-9 ? $dir->z / $flat : 1.0,
            'hu' => $follower->length * 0.5, 'hv' => $follower->width * 0.5,
        ];
    }

    /**
     * Everything that can stand in a follower's way, by entity id. A circle has a radius, a
     * box the axis u its half extent hu runs along and hv across it.
     *
     * @return array<int, array{x: float, z: float, bottom: float, top: float, radius: float, ux: float, uz: float, hu: float, hv: float}>
     */
    private function bodies(World $world): array
    {
        $bodies = [];

        foreach ($world->query(RigidBody3D::class, BoxCollider3D::class, Transform3D::class) as $entity) {
            $collider = $entity->get(BoxCollider3D::class);
            if ($entity->get(RigidBody3D::class)->bodyType !== BodyType::Dynamic || $collider->isTrigger) {
                continue;
            }
            $aabb = $collider->getWorldAABB($entity->get(Transform3D::class)->getWorldMatrix());
            $min = $aabb['min'];
            $max = $aabb['max'];
            $bodies[$entity->id] = [
                'x' => ($min->x + $max->x) * 0.5, 'z' => ($min->z + $max->z) * 0.5,
                'bottom' => $min->y, 'top' => $max->y, 'radius' => 0.0, 'ux' => 1.0, 'uz' => 0.0,
                'hu' => ($max->x - $min->x) * 0.5, 'hv' => ($max->z - $min->z) * 0.5,
            ];
        }

        // Later entries replace earlier ones: the more exact shape wins.
        foreach ($world->query(CharacterController3D::class, Transform3D::class) as $entity) {
            $controller = $entity->get(CharacterController3D::class);
            $p = $this->worldPosition($entity->get(Transform3D::class));
            $bodies[$entity->id] = [
                'x' => $p->x, 'z' => $p->z,
                'bottom' => $p->y - $controller->height * 0.5, 'top' => $p->y + $controller->height * 0.5,
                'radius' => $controller->radius, 'ux' => 1.0, 'uz' => 0.0, 'hu' => 0.0, 'hv' => 0.0,
            ];
        }

        foreach ($world->query(GateActivator::class, Transform3D::class) as $entity) {
            $activator = $entity->get(GateActivator::class);
            if ($activator->blocks) {
                $bodies[$entity->id] = $this->box($entity->get(Transform3D::class), $activator->width, $activator->height, $activator->depth);
            }
        }

        foreach ($world->query(RouteObstacle::class, Transform3D::class) as $entity) {
            $obstacle = $entity->get(RouteObstacle::class);
            $bodies[$entity->id] = $this->box($entity->get(Transform3D::class), $obstacle->width, $obstacle->height, $obstacle->depth);
        }

        foreach ($world->query(RouteFollower::class, Transform3D::class) as $entity) {
            $follower = $entity->get(RouteFollower::class);
            $run = $world->tryGetComponent($entity->id, TransportRun::class);
            $plan = $run instanceof TransportRun
                ? $run->cycle($follower->path()->length())
                : $follower->timetable();
            $bodies[$entity->id] = $this->footprint($follower, $plan->sample($follower->clock));
        }

        return $bodies;
    }

    /** @return array{x: float, z: float, bottom: float, top: float, radius: float, ux: float, uz: float, hu: float, hv: float} */
    private function box(Transform3D $transform, float $width, float $height, float $depth): array
    {
        $p = $this->worldPosition($transform);
        $x = $transform->rotation->rotateVec3(new Vec3(1.0, 0.0, 0.0));
        $flat = hypot($x->x, $x->z);

        return [
            'x' => $p->x, 'z' => $p->z, 'bottom' => $p->y - $height * 0.5, 'top' => $p->y + $height * 0.5,
            'radius' => 0.0,
            'ux' => $flat > 1e-9 ? $x->x / $flat : 1.0,
            'uz' => $flat > 1e-9 ? $x->z / $flat : 0.0,
            'hu' => $width * 0.5, 'hv' => $depth * 0.5,
        ];
    }

    private function worldPosition(Transform3D $transform): Vec3
    {
        return $transform->parentEntityId === null ? $transform->position : $transform->getWorldPosition();
    }

    /** @return array<int, array{x: float, z: float, floor: float, height: float, lift: float, ux: float, uz: float, halfWidth: float, halfDepth: float, clearance: float}> */
    private function gates(World $world): array
    {
        $gates = [];
        foreach ($world->query(RollerShutter::class, Transform3D::class) as $entity) {
            $shutter = $entity->get(RollerShutter::class);
            $transform = $entity->get(Transform3D::class);
            $right = $transform->rotation->rotateVec3(new Vec3(1.0, 0.0, 0.0));
            $flat = hypot($right->x, $right->z);
            $gates[$entity->id] = [
                'x' => $transform->position->x, 'z' => $transform->position->z,
                'floor' => $shutter->floorY ?? $transform->position->y - $shutter->lift,
                'height' => $shutter->height, 'lift' => $shutter->lift,
                'ux' => $flat > 1e-9 ? $right->x / $flat : 1.0,
                'uz' => $flat > 1e-9 ? $right->z / $flat : 0.0,
                'halfWidth' => $shutter->width * 0.5, 'halfDepth' => $shutter->thickness * 0.5,
                'clearance' => max(0.0, $shutter->clearance),
            ];
        }

        return $gates;
    }
}
