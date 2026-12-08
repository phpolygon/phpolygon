<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/**
 * How the body moves out of the way while the camera looks out of its eyes. The
 * defaults suit an eye on the body's axis with a near plane of 0.3 m.
 */
final readonly class FirstPersonTuning
{
    public function __construct(
        /** The trunk leans back about the waist (radians); the shoulders go with it. */
        public float $lean = 0.40,
        /** The arms swing forward, which keeps the hands where they are. */
        public float $armSwing = 0.34,
        public float $drop = 0.08,
        public float $back = 0.17,
        /** The hips and thighs slim and move together so they stay under the shirt. */
        public float $seatGirth = 0.93,
        public float $thighGirth = 0.90,
        public float $legsIn = 0.014,
        /** Height of the waist above the sole plane. */
        public float $waistY = 0.95,
        /** Head pitch pivot above the shoulder joint. */
        public float $neckPivotAboveShoulder = 0.18,
    ) {}
}
