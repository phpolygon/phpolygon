<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\EntityRef;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Vec3;

/**
 * A humanoid figure that pushes, pulls or helps carry another entity - a cart, a barrow, a stretcher, a pallet on
 * a {@see RouteFollower}. On the figure root, next to {@see HumanoidWalker} and a {@see NavMeshAgent} (which only
 * stands in for "how fast is the figure moving"). Driven by {@see \PHPolygon\System\HaulLinkSystem}.
 *
 * The carrier publishes where the hands go ({@see $rightHandle}, {@see $leftHandle}) and where the figure
 * stands ({@see $stand}), both in the carrier's own frame (+Z forward, +X = its left, origin at its ground
 * point), so they follow the carrier's pose - turning at corners, tilting on a ramp ({@see RouteFollower::$followSlope}).
 * Every tick the figure is put there, faces the way the carrier does, walks at the speed it moves, and its hands
 * are on the handles ({@see HumanoidHaul} in world space). Two figures on one carrier (front and back of a
 * stretcher) are two links with different handles and stand points.
 *
 * Walking backwards against the figure's facing is not supported (see HumanoidHaul): a carrier that reverses
 * without turning ({@see RouteFollower::$reverseOnReturn}) turns the figure round with it.
 */
#[Serializable]
#[Category('Animation')]
class HaulLink extends AbstractComponent
{
    /** Entity that carries the load; needs a {@see Transform3D}. */
    #[Property]
    #[EntityRef]
    public int $carrierId;

    /** Where the figure's own right hand (part Hand_0) goes, in the carrier's frame. */
    #[Property]
    public Vec3 $rightHandle;

    /** Where the figure's own left hand (part Hand_1) goes, in the carrier's frame. */
    #[Property]
    public Vec3 $leftHandle;

    /** Where the figure root stands, in the carrier's frame (y = height above the carrier's ground point). */
    #[Property]
    public Vec3 $stand;

    /** Upper body tilt about the hips, radians, positive = forward. */
    #[Property]
    public float $lean;

    /** Add the figure to the crew of the carrier's {@see RouteFollower}, so the carrier never waits for it. */
    #[Property]
    public bool $joinCrew = true;

    /** 0..1 how firmly the hands are on the handles; ease it to take hold or let go. */
    #[Property]
    public float $weight = 1.0;

    /** Fastest turn of the figure's own facing in radians per second (turning to a rest facing and back to the carrier's heading). */
    #[Property]
    public float $turnSpeed = 3.0;

    /** How fast the hands take hold or let go and the figure moves to or from its rest spot: share of the full change per second. */
    #[Property]
    public float $easeRate = 2.5;

    /** What the figure looks at while it rests: '' = carrying (carrier's heading), 'yaw', 'point' or 'entity'. Set it through {@see rest()} and friends. */
    #[Property]
    public string $restMode = '';

    /** Heading to rest facing, radians, world heading: 0 looks along +Z, pi/2 along +X. */
    #[Property]
    public float $restYaw = 0.0;

    /** World point to rest looking at ('point'). */
    #[Property]
    public ?Vec3 $restPoint = null;

    /** Entity to rest looking at ('entity'); its world position is read every tick, a gone entity keeps the last heading. */
    #[Property]
    #[EntityRef]
    public int $restEntity = 0;

    /** Where to stand while resting, in the carrier's frame (null = where it carries). */
    #[Property]
    public ?Vec3 $restStand = null;

    /** The figure's own heading, eased toward the carrier's or the rest facing; null until the first update. */
    #[Hidden]
    public ?float $yaw = null;

    /** The figure is still turning back to the carrier's heading after a rest. */
    #[Hidden]
    public bool $returning = false;

    /** 0 carrying .. 1 fully at rest (hands free, at the rest spot). */
    #[Hidden]
    public float $restAmount = 0.0;

    /** Where the figure was at the last update, for its speed. */
    #[Hidden]
    public ?Vec3 $lastPosition = null;

    /** Crew membership has been registered. */
    #[Hidden]
    public bool $crewed = false;

    public function __construct(
        int $carrierId = 0,
        ?Vec3 $rightHandle = null,
        ?Vec3 $leftHandle = null,
        ?Vec3 $stand = null,
        float $lean = 0.15,
    ) {
        $this->carrierId = $carrierId;
        $this->rightHandle = $rightHandle ?? new Vec3(-0.25, 0.9, 0.0);
        $this->leftHandle = $leftHandle ?? new Vec3(0.25, 0.9, 0.0);
        $this->stand = $stand ?? new Vec3(0.0, 0.0, -0.6);
        $this->lean = $lean;
    }

    /**
     * Rest facing a heading: the hands let go (eased by {@see $easeRate}), the figure turns to $yaw at {@see $turnSpeed}
     * and, with $stand, walks to that spot in the carrier's frame. The figure stays linked to the carrier.
     */
    public function rest(float $yaw, ?Vec3 $stand = null): void
    {
        $this->restMode = 'yaw';
        $this->restYaw = $yaw;
        $this->restPoint = null;
        $this->restEntity = 0;
        $this->restStand = $stand;
    }

    /** Rest turned toward a world point (a spot, a gate, a screen); the heading follows the point's bearing from the figure. */
    public function restLookingAt(Vec3 $point, ?Vec3 $stand = null): void
    {
        $this->rest($this->restYaw, $stand);
        $this->restMode = 'point';
        $this->restPoint = $point;
    }

    /** Rest turned toward another entity (a figure, a door) and turning with it as it moves. */
    public function restLookingAtEntity(int $entityId, ?Vec3 $stand = null): void
    {
        $this->rest($this->restYaw, $stand);
        $this->restMode = 'entity';
        $this->restEntity = $entityId;
    }

    /** Back to carrying: the hands take hold again and the figure turns to the carrier's heading and walks back to its stand point. */
    public function resume(): void
    {
        $this->restMode = '';
        $this->restPoint = null;
        $this->restEntity = 0;
        // restStand stays: the way back to the stand point is eased from it by $restAmount.
    }

    public function isResting(): bool
    {
        return $this->restMode !== '';
    }

    /**
     * Pushing: the handles are at the back of the carrier, the figure stands behind them.
     *
     * @param float $handleWidth distance between the hands
     * @param float $handleHeight above the carrier's ground point
     * @param float $handleZ along the carrier (negative = behind its middle)
     * @param float $standBehind how far behind the handles the figure root stands
     */
    public static function push(int $carrierId, float $handleWidth, float $handleHeight, float $handleZ, float $standBehind, float $lean = 0.2): self
    {
        return new self(
            $carrierId,
            new Vec3(-$handleWidth / 2.0, $handleHeight, $handleZ),
            new Vec3($handleWidth / 2.0, $handleHeight, $handleZ),
            new Vec3(0.0, 0.0, $handleZ - $standBehind),
            $lean,
        );
    }

    /**
     * Pulling: the handles are at the front of the carrier, the figure walks ahead of them.
     *
     * @param float $handleZ along the carrier (positive = ahead of its middle)
     * @param float $standAhead how far in front of the handles the figure root stands
     */
    public static function pull(int $carrierId, float $handleWidth, float $handleHeight, float $handleZ, float $standAhead, float $lean = 0.15): self
    {
        return new self(
            $carrierId,
            new Vec3(-$handleWidth / 2.0, $handleHeight, $handleZ),
            new Vec3($handleWidth / 2.0, $handleHeight, $handleZ),
            new Vec3(0.0, 0.0, $handleZ + $standAhead),
            $lean,
        );
    }

    /**
     * One end of something carried by two: the hands on the given handles, the figure at the given stand point (front and back of a stretcher: two links).
     */
    public static function carryEnd(int $carrierId, Vec3 $rightHandle, Vec3 $leftHandle, Vec3 $stand, float $lean = -0.06): self
    {
        return new self($carrierId, $rightHandle, $leftHandle, $stand, $lean);
    }
}
