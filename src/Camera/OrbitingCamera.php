<?php

declare(strict_types=1);

namespace PHPolygon\Camera;

/** A {@see GroundCamera} that can also be turned and tilted around what it looks at. */
interface OrbitingCamera extends GroundCamera
{
    /**
     * Turn and tilt at once (a mouse drag), in degrees. Positive yaw moves the eye
     * counter-clockwise seen from above, positive pitch looks down more steeply.
     */
    public function orbit(float $yawDegrees, float $pitchDegrees): void;
}
