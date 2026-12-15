<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\Character\BodyDimensions;
use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Vec3;

/**
 * A figure pushes, pulls or carries something: both hands are on two grip sockets instead of swinging with the
 * stride. The legs keep walking as before. Sits next to {@see HumanoidWalker} on the figure root; standing figures
 * pass it to {@see \PHPolygon\Character\FigureStance::standingTransforms()}. Solved by
 * {@see \PHPolygon\Character\HaulRig}.
 *
 * A grip is where the CENTRE of the hand goes. Frame: the figure root (+Z forward, y above the soles, +X = the
 * figure's own left, so the right hand is at -X); with {@see $worldSpace} a world position instead. A grip the arm
 * cannot reach leaves the arm stretched toward it.
 */
#[Serializable]
#[Category('Animation')]
class HumanoidHaul extends AbstractComponent
{
    /** Grip of the figure's own right hand (part Hand_0, at -X). */
    #[Property]
    public Vec3 $rightGrip;

    /** Grip of the figure's own left hand (part Hand_1, at +X). */
    #[Property]
    public Vec3 $leftGrip;

    /** Upper body tilt about the hips in radians, positive = forward. The head stays level. */
    #[Property]
    public float $lean;

    /**
     * Grip heights are above the floor, not above the figure root: the hands (and the figure's load part) stay level
     * while the hips dip with the stride. For things that roll on the ground. Ignored for world grips.
     */
    #[Property]
    public bool $groundRelative;

    /** The grips are world positions (a load that is moved on its own); update them before the walk system runs. */
    #[Property]
    public bool $worldSpace;

    /** 0 = the gait's own arms, 1 = hands on the grips; ease it to take hold or let go. */
    #[Property]
    public float $weight;

    /** Direction the elbows bend toward; x is "outward" and is mirrored for the right arm. */
    #[Property]
    public Vec3 $elbowPole;

    public function __construct(
        ?Vec3 $rightGrip = null,
        ?Vec3 $leftGrip = null,
        float $lean = 0.0,
        bool $groundRelative = false,
        bool $worldSpace = false,
        float $weight = 1.0,
        ?Vec3 $elbowPole = null,
    ) {
        $this->rightGrip = $rightGrip ?? new Vec3(-0.2, 1.0, 0.35);
        $this->leftGrip = $leftGrip ?? new Vec3(0.2, 1.0, 0.35);
        $this->lean = $lean;
        $this->groundRelative = $groundRelative;
        $this->worldSpace = $worldSpace;
        $this->weight = $weight;
        $this->elbowPole = $elbowPole ?? new Vec3(0.25, -0.15, -1.0);
    }

    /**
     * Pushing a cart or barrow that rolls in front.
     *
     * @param float $gripWidth distance between the two grips
     * @param float $gripHeight above the floor
     * @param float $gripForward ahead of the figure root
     */
    public static function push(float $gripWidth, float $gripHeight, float $gripForward, float $lean = 0.2): self
    {
        return new self(
            new Vec3(-$gripWidth / 2.0, $gripHeight, $gripForward),
            new Vec3($gripWidth / 2.0, $gripHeight, $gripForward),
            $lean,
            groundRelative: true,
        );
    }

    /**
     * Walking forward and dragging a cart or barrow that follows behind.
     *
     * @param float $gripWidth distance between the two grips
     * @param float $gripHeight above the floor
     * @param float $gripBehind behind the figure root
     */
    public static function pull(float $gripWidth, float $gripHeight, float $gripBehind, float $lean = 0.15): self
    {
        return new self(
            new Vec3(-$gripWidth / 2.0, $gripHeight, -$gripBehind),
            new Vec3($gripWidth / 2.0, $gripHeight, -$gripBehind),
            $lean,
            groundRelative: true,
        );
    }

    /**
     * Carrying a box in front: the hands hold its two side faces, in its lower half. The box belongs to the figure
     * root (child at $boxCentre), so it moves with the body.
     *
     * @param Vec3 $boxSize full extents
     * @param Vec3 $boxCentre in the figure root's frame
     */
    public static function carry(
        Vec3 $boxSize,
        Vec3 $boxCentre,
        BodyDimensions $body = new BodyDimensions(),
        float $lean = -0.06,
    ): self {
        $x = ($boxSize->x + $body->handWidth) / 2.0;
        $y = $boxCentre->y - $boxSize->y / 4.0;

        return new self(
            new Vec3($boxCentre->x - $x, $y, $boxCentre->z),
            new Vec3($boxCentre->x + $x, $y, $boxCentre->z),
            $lean,
        );
    }
}
