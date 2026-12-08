<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/** How a figure stands at rest. */
final readonly class Stance
{
    public function __construct(
        /** The arms hang a little away from the hips (rotation about Z, radians). */
        public float $armAbduction = 0.07,
        /** Soft forward bend of the elbow (radians). */
        public float $elbowRest = 0.14,
        /** The most a standing leg folds to reach higher ground (a step, not a wall). */
        public float $maxLegLift = 0.3,
        /** Facing steps of the sole table kept for re-posing on uneven ground. */
        public int $soleTableSteps = 24,
    ) {}
}
