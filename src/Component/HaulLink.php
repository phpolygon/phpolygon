<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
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
