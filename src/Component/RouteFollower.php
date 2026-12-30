<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\EntityRef;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Polyline;
use PHPolygon\Math\Vec3;
use PHPolygon\Transport\RouteEnd;
use PHPolygon\Transport\RouteSample;
use PHPolygon\Transport\RouteTimetable;

/**
 * An entity that drives (or walks) along a route of way points: a carrier, a cart, a
 * ferry, a patrol. Driven by {@see \PHPolygon\System\RouteFollowerSystem}.
 *
 * Its place is a function of {@see $clock} alone ({@see RouteTimetable}, or the
 * {@see TransportRun} on the same entity), so saving the component saves the place. The
 * clock stands still - fully or in part - while something is in the way: the follower
 * never moves into a body and never pushes one.
 *
 * The entity has to be top-level (route points are world space) and looks along its local
 * +Z; its position is the point on the route, i.e. the ground under its middle. The
 * system is the only writer of position and rotation. For wheels, give a child a
 * {@see SignalSpin} with $followRoute; to open and be seen by roller shutters, add a
 * {@see GateActivator} as well.
 */
#[Serializable]
#[Category('Motion')]
class RouteFollower extends AbstractComponent
{
    /** @var list<float> polyline, flat x, y, z per point; change it through setPoints() */
    #[Property]
    public array $points = [];

    /** @var list<float> flat pairs: distance along the route, seconds to dwell there */
    #[Property]
    public array $stops = [];

    /** Cruising speed, m/s. */
    #[Property]
    public float $speed = 1.0;

    /** m/s², also braking before a stop; 0 = full speed at once. */
    #[Property]
    public float $acceleration = 0.0;

    #[Property]
    public RouteEnd $end = RouteEnd::Once;

    /** Footprint: full extent across the direction of travel (m). */
    #[Property]
    public float $width = 1.0;

    /** Full extent along the direction of travel (m). */
    #[Property]
    public float $length = 1.5;

    /** Height above the route point (m). */
    #[Property]
    public float $height = 1.5;

    /** Gap kept in front of the footprint to whatever is in the way (m, design value). */
    #[Property]
    public float $margin = 0.5;

    /** Gap needed beside the footprint (m, design value). */
    #[Property]
    public float $sideMargin = 0.2;

    /** The follower slows over this distance before something in its way (m, design value); 0 = stops short. */
    #[Property]
    public float $slowDistance = 2.0;

    /** Seconds to get from standing back to full speed (design value). */
    #[Property]
    public float $restartRamp = 0.8;

    /** Drive back without turning around: the entity keeps facing outwards. */
    #[Property]
    public bool $reverseOnReturn = false;

    /** Radians added to the travel direction for models that do not look along +Z. */
    #[Property]
    public float $yawOffset = 0.0;

    /** Bool channel that has to be on for the clock to run ('' = always). */
    #[Property]
    public string $runChannel = '';

    /** Entity holding the {@see Signals}; null = this entity, or its nearest ancestor that has them. */
    #[Property]
    #[EntityRef]
    public ?int $source = null;

    #[Property]
    public bool $avoidObstacles = true;

    /**
     * Also wait for a figure moved by a {@see NavMeshAgent} alone (no character controller): a circle of
     * its avoidance radius, {@see RouteFollowerSystem::AGENT_HEIGHT} high, on the ground at its position.
     * Off by default: an agent nobody asked to be waited for used to be driven through.
     */
    #[Property]
    public bool $avoidAgents = false;

    /**
     * Also wait for static box colliders (walls, crates, pillars; triggers never): the follower stops in front
     * of them instead of driving through. Floors are not in the way, a body has to reach above the route point.
     * A box turned about the vertical axis counts as that box, any other turn as its bounding box. Off by default:
     * a route that grazes a wall (a doorway cut too narrow for the margins) would stop for ever.
     */
    #[Property]
    public bool $avoidStatic = false;

    /**
     * Tilt the entity with the route's slope: pitch about its own X axis from the chord of its footprint
     * (a cart's nose lifts when its front reaches the ramp, not before). Off = upright, yaw only.
     */
    #[Property]
    public bool $followSlope = false;

    /**
     * Where the wheels touch the ground: offsets from the entity's origin along its nose, metres (positive = in
     * front). With two or more, the entity rests on the route's profile at exactly those places, whatever
     * {@see $followSlope} says: pitched along the line from the rearmost to the foremost contact and lifted so
     * that no contact ever sinks below the route (a middle axle on a bump carries the body). Empty = off.
     *
     * @var list<float>
     */
    #[Property]
    public array $wheelContacts = [];

    /**
     * Fastest turn about the vertical axis in radians per second; 0 (default) = the heading snaps to the
     * route's direction at every vertex, as it always did. Above 0 the heading eases toward the route's
     * direction at most this fast (constant rate, shortest way round), so a cart takes a corner
     * as a curve and a figure linked to it ({@see HaulLink}) turns with it. The cart then cuts the corner by up
     * to its turn radius: at speed v and rate w that is about v / w metres.
     */
    #[Property]
    public float $maxYawRate = 0.0;

    /** Heading the eased turn has reached; null until the first pose. */
    #[Hidden]
    public ?float $smoothedYaw = null;

    /** Laps of a {@see RouteEnd::Loop} route (round trips of a back-and-forth one) done so far. */
    #[Property]
    public int $laps = 0;

    /** @var list<float> route to take over at the next lap, flat x, y, z per point; see queueRoute() */
    #[Property]
    public array $queuedPoints = [];

    /** @var list<float> flat pairs (distance, seconds) of the queued route */
    #[Property]
    public array $queuedStops = [];

    #[Property]
    public bool $routeQueued = false;

    /** Hold roller shutters on the route open and wait while their curtain is in the way. */
    #[Property]
    public bool $holdGates = true;

    /**
     * Above 0: further than this from the camera the follower is simulated but not drawn.
     * An entity in the Far activity tier is treated the same way.
     */
    #[Property]
    public float $maxDistance = 0.0;

    /** Whether "not drawn" hides the meshes (off: only cargo and wheels stop being updated). */
    #[Property]
    public bool $hideWhenFar = true;

    /** The motion's one state: seconds of undisturbed driving and dwelling. */
    #[Property]
    public float $clock = 0.0;

    /** Share of the planned speed it is getting; climbs back to 1 over {@see $restartRamp}. */
    #[Property]
    public float $drive = 1.0;

    /** @var list<int> entities that are never in this follower's way, see addCrew() */
    #[Property]
    #[EntityRef]
    public array $crew = [];

    /** @var array<int, Transform3D> crew id => the transform it was seen with, to notice a reused id */
    #[Hidden]
    public array $crewSeen = [];

    /** @var list<int> entities whose mesh was hidden because the follower is far */
    #[Property]
    #[EntityRef]
    public array $hiddenMeshes = [];

    /** Where the plan is, as of the last update. */
    #[Hidden]
    public ?RouteSample $sample = null;

    /** Metres the wheels have rolled; negative steps while reversing. */
    #[Hidden]
    public float $wheelTravel = 0.0;

    /** Entity in the way (0 = none). */
    #[Hidden]
    public int $blockedBy = 0;

    /** Simulated without being drawn in the last update. */
    #[Hidden]
    public bool $far = false;

    #[Hidden]
    private ?Polyline $polyline = null;

    #[Hidden]
    private ?RouteTimetable $timetable = null;

    #[Hidden]
    private string $timetableKey = '';

    /** @param list<Vec3> $points */
    public function __construct(
        array $points = [],
        float $speed = 1.0,
        RouteEnd $end = RouteEnd::Once,
        float $acceleration = 0.0,
        float $width = 1.0,
        float $length = 1.5,
        float $height = 1.5,
    ) {
        $this->setPoints($points);
        $this->speed = $speed;
        $this->end = $end;
        $this->acceleration = $acceleration;
        $this->width = $width;
        $this->length = $length;
        $this->height = $height;
    }

    /** @param list<Vec3> $points e.g. the way points of {@see \PHPolygon\Navigation\NavGrid::findPath()} */
    public function setPoints(array $points): void
    {
        $this->points = Polyline::flatten($points);
        $this->polyline = null;
        $this->timetable = null;
    }

    /**
     * Swap route and stops when the running lap ends (a looping or back-and-forth route; the clock then
     * starts again at 0 on the new one), so a transport can change its round - other stops, a detour -
     * without a jump in the middle of a lap. The new route has to begin where this lap ends: its first
     * stop, for a loop. A second call replaces the first; {@see cancelQueuedRoute()} drops it.
     *
     * @param list<Vec3> $points
     * @param list<array{0: float, 1: float}> $stops [distance along the new route, seconds]
     */
    public function queueRoute(array $points, array $stops = []): void
    {
        $this->queuedPoints = Polyline::flatten($points);
        $this->queuedStops = [];
        foreach ($stops as [$distance, $seconds]) {
            $this->queuedStops[] = (float) $distance;
            $this->queuedStops[] = (float) $seconds;
        }
        $this->routeQueued = true;
    }

    /** Make the queued route the route (what the system does at the wrap). */
    public function takeQueuedRoute(): void
    {
        if (!$this->routeQueued) {
            return;
        }
        $this->points = $this->queuedPoints;
        $this->stops = $this->queuedStops;
        $this->polyline = null;
        $this->timetable = null;
        $this->cancelQueuedRoute();
    }

    public function cancelQueuedRoute(): void
    {
        $this->queuedPoints = [];
        $this->queuedStops = [];
        $this->routeQueued = false;
    }

    /** Stop for $seconds at $distance metres along the route. Returns the stop's index. */
    public function addStop(float $distance, float $seconds): int
    {
        $this->stops[] = $distance;
        $this->stops[] = $seconds;

        return intdiv(count($this->stops), 2) - 1;
    }

    public function path(): Polyline
    {
        return $this->polyline ??= new Polyline($this->points);
    }

    /** The plan of this follower's own stops and speed (without a {@see TransportRun}). */
    public function timetable(): RouteTimetable
    {
        $key = implode(',', [$this->speed, $this->acceleration, $this->end->value, ...$this->stops, $this->path()->length()]);
        if ($this->timetable === null || $key !== $this->timetableKey) {
            $stops = [];
            for ($i = 0, $n = count($this->stops) - 1; $i < $n; $i += 2) {
                $stops[] = [(float) $this->stops[$i], (float) $this->stops[$i + 1]];
            }
            $this->timetable = new RouteTimetable($this->path()->length(), $stops, $this->speed, $this->acceleration, $this->end);
            $this->timetableKey = $key;
        }

        return $this->timetable;
    }

    /**
     * Never wait for this entity or its children: whoever pulls or pushes the follower, rides
     * on it or walks beside it as part of it. The follower may then drive into it - keeping the
     * two together is the game's business. Add the entity once it exists: a member that is gone
     * at an update is dropped from the crew.
     */
    public function addCrew(int $entityId): void
    {
        if (!in_array($entityId, $this->crew, true)) {
            $this->crew[] = $entityId;
        }
    }

    public function removeCrew(int $entityId): void
    {
        $this->crew = array_values(array_filter($this->crew, static fn (int $id): bool => $id !== $entityId));
        unset($this->crewSeen[$entityId]);
    }

    public function isCrew(int $entityId): bool
    {
        return in_array($entityId, $this->crew, true);
    }

    /** Metres along the route as of the last update. */
    public function distance(): float
    {
        return $this->sample === null ? 0.0 : $this->sample->distance;
    }

    public function isBlocked(): bool
    {
        return $this->blockedBy !== 0;
    }

    public function isFinished(): bool
    {
        return $this->sample !== null && $this->sample->finished;
    }

    /** Back to the start of the plan. */
    public function restart(): void
    {
        $this->clock = 0.0;
        $this->drive = 1.0;
        $this->sample = null;
    }
}
