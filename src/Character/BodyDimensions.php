<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/**
 * Joint lengths, heights above the sole plane and nominal extents of a humanoid
 * figure, in world units (defaults: an adult of about 1.8 m). The mesh kit, the
 * part layout, the gait and the first-person body all read these - never the
 * meshes themselves.
 */
final readonly class BodyDimensions
{
    public function __construct(
        public float $upperArmLength = 0.30,
        public float $forearmLength = 0.26,
        public float $thighLength = 0.42,
        public float $calfLength = 0.40,
        /** Centres of the body masses above the sole plane (standing figure). */
        public float $torsoY = 1.10,
        public float $pelvisY = 0.80,
        public float $neckY = 1.45,
        /** Shoulder joint height above the sole plane. */
        public float $shoulderY = 1.36,
        /** Lateral half-separation of the hip joints and of the shoulder joints. */
        public float $legSpacing = 0.10,
        public float $armSpacing = 0.205,
        /** The hanging hand: thickness (X), length from wrist to fingertips (Y), width incl. thumb (Z). */
        public float $handWidth = 0.05,
        public float $handHeight = 0.18,
        public float $handDepth = 0.11,
        /** Gap between the wrist and the top of the hand's box. */
        public float $handGap = 0.004,
        /** The shoe's box: across, tall at the toe, heel to toe. A figure stands on its corners. */
        public float $footWidth = 0.12,
        public float $footHeight = 0.088,
        public float $footDepth = 0.286,
        public float $ankleHeight = 0.05,
        /** How far the shoe's centre lies ahead of the ankle. */
        public float $footForward = 0.06,
    ) {}

    /** Hand centre below the wrist (the forearm tip). */
    public function handDrop(): float
    {
        return $this->handHeight / 2.0 + $this->handGap;
    }

    /** Foot centre below the ankle; the box bottom is then the sole plane. */
    public function footDrop(): float
    {
        return $this->ankleHeight - $this->footHeight / 2.0;
    }

    /** Hip joint height: the standing leg chain on top of the ankle. */
    public function hipHeight(): float
    {
        return $this->ankleHeight + $this->calfLength + $this->thighLength;
    }
}
