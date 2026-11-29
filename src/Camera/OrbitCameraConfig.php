<?php

declare(strict_types=1);

namespace PHPolygon\Camera;

use InvalidArgumentException;

/**
 * Lens, limits, step sizes and smoothing of an {@see OrbitCamera}. Immutable.
 * Angles are in degrees; pitch is the elevation of the eye above the ground plane
 * (0 level, positive looks down), distances are world units.
 *
 * The defaults are neutral starting values; a game passes its own.
 */
final readonly class OrbitCameraConfig
{
    /** Elevation of the top view. */
    public float $topPitch;

    /**
     * @param float $fov vertical field of view
     * @param float $minDistance closest distance to the target
     * @param float $maxDistance farthest distance; framing a large subject may go beyond it
     * @param float $minPitch flattest elevation, above -90
     * @param float $maxPitch steepest elevation, below 90 (straight down has no up vector)
     * @param float $defaultPitch elevation of the framed view
     * @param ?float $topPitch elevation of the top view; null = $maxPitch
     * @param float $yawStep degrees per {@see OrbitCamera::rotate()} step
     * @param float $pitchStep degrees per {@see OrbitCamera::tilt()} step
     * @param float $zoomStep distance factor per zoom step (one wheel notch), above 1
     * @param float $zoomRate smoothing rate of distance and centre, per second
     * @param float $turnRate smoothing rate of yaw and pitch, per second
     * @param float $heightRate smoothing rate of the ground plane height, per second
     * @param float $panLimit longest pan per call as a share of the shown distance (INF = unlimited);
     *     near the horizon one pixel covers a great many units
     * @param float $anchorReach a zoom anchor farther from the centre than this times the shown
     *     distance is ignored (INF = always used); a flat view would fling the camera away
     */
    public function __construct(
        public float $fov = 45.0,
        public float $near = 0.1,
        public float $far = 1000.0,
        public float $minDistance = 2.0,
        public float $maxDistance = 200.0,
        public float $minPitch = 10.0,
        public float $maxPitch = 85.0,
        public float $defaultPitch = 45.0,
        ?float $topPitch = null,
        public float $yawStep = 15.0,
        public float $pitchStep = 10.0,
        public float $zoomStep = 1.2,
        public float $zoomRate = SmoothGroundView::DEFAULT_RATE,
        public float $turnRate = 12.0,
        public float $heightRate = 14.0,
        public float $panLimit = 0.5,
        public float $anchorReach = 1.5,
    ) {
        $this->topPitch = $topPitch ?? $maxPitch;

        $positive = [
            'fov' => $fov, 'near' => $near, 'far' => $far, 'minDistance' => $minDistance,
            'maxDistance' => $maxDistance, 'yawStep' => $yawStep, 'pitchStep' => $pitchStep,
            'zoomRate' => $zoomRate, 'turnRate' => $turnRate, 'heightRate' => $heightRate,
        ];
        foreach ($positive as $name => $value) {
            self::ensure(is_finite($value) && $value > 0.0, "{$name} must be a finite number > 0");
        }
        self::ensure($fov < 180.0, 'fov must be below 180');
        self::ensure($near < $far, 'near must be below far');
        self::ensure($minDistance <= $maxDistance, 'minDistance must not exceed maxDistance');
        // Written as positive conditions so that NAN fails them.
        self::ensure($minPitch > -90.0 && $maxPitch < 90.0, 'pitch limits must lie between -90 and 90 (exclusive)');
        self::ensure($minPitch <= $maxPitch, 'minPitch must not exceed maxPitch');
        self::ensure($defaultPitch >= $minPitch && $defaultPitch <= $maxPitch, 'defaultPitch must lie within the pitch limits');
        self::ensure($this->topPitch >= $minPitch && $this->topPitch <= $maxPitch, 'topPitch must lie within the pitch limits');
        self::ensure(is_finite($zoomStep) && $zoomStep > 1.0, 'zoomStep must be a finite number > 1');
        self::ensure($panLimit > 0.0, 'panLimit must be > 0');
        self::ensure($anchorReach >= 0.0, 'anchorReach must be >= 0');
    }

    private static function ensure(bool $holds, string $message): void
    {
        if (!$holds) {
            throw new InvalidArgumentException("OrbitCameraConfig: {$message}.");
        }
    }
}
