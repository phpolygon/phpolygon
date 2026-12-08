<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/**
 * The face in the head frame (origin = head centre, +Z = front, +X = the
 * figure's own left). "Lift" is the distance out of the skin along its normal.
 * The defaults are a neutral face that belongs to the default {@see HeadSpec}.
 */
final readonly class FaceSpec
{
    /**
     * @param array{0: float, 1: float, 2: float} $eyeRadii   Eye-white semi-axes (width, height, depth).
     * @param array{0: float, 1: float, 2: float} $pupilRadii Iris semi-axes.
     * @param array{0: float, 1: float, 2: float, 3: float} $noseRadii Nose profile radii, bottom to top.
     */
    public function __construct(
        public float $eyeX = 0.040,
        public float $eyeY = -0.007,
        public array $eyeRadii = [0.015, 0.012, 0.007],
        public float $eyeLift = -0.004,
        public array $pupilRadii = [0.0072, 0.0085, 0.0045],
        public float $pupilLift = 0.0,
        /** Pupil shift toward the nose and vertically, so both eyes look straight ahead. */
        public float $pupilInward = 0.0015,
        public float $pupilRise = -0.001,
        public float $glintRadius = 0.0022,
        /** Depth of a catch-light as a fraction of its radius. */
        public float $glintFlatness = 0.45,
        public float $glintLift = 0.0045,
        /** Both catch-lights are shifted the same way (one light). */
        public float $glintShiftX = -0.003,
        public float $glintShiftY = 0.0033,
        public float $browY = 0.036,
        public float $browInnerX = 0.020,
        public float $browOuterX = 0.060,
        public float $browRadius = 0.0042,
        public float $browArch = 0.005,
        public float $browFall = 0.002,
        public float $browLift = 0.0006,
        public float $noseY = -0.036,
        public float $noseHalfHeight = 0.019,
        /** Distance of the second profile point from either end of the nose. */
        public float $noseInset = 0.004,
        /** Height of the two middle profile points around the nose centre (+/-). */
        public float $noseBandY = 0.005,
        public array $noseRadii = [0.0075, 0.0105, 0.0090, 0.0048],
        /** How much further forward the lower half sits (a gentle wedge). */
        public float $noseWedge = 0.55,
        public float $noseLift = -0.004,
        public float $mouthY = -0.066,
        public float $mouthHalfWidth = 0.022,
        public float $mouthRadius = 0.0032,
        /** How far the corners turn up. */
        public float $mouthCurve = 0.003,
        public float $mouthLift = 0.0004,
    ) {}
}
