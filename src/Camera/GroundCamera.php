<?php

declare(strict_types=1);

namespace PHPolygon\Camera;

use PHPolygon\Math\Vec3;

/**
 * A camera that looks at a horizontal plane and can be dragged and zoomed over
 * it - perspective or orthographic. This is what {@see CameraPointerControl}
 * drives; implement {@see OrbitingCamera} when it can also be turned and tilted.
 */
interface GroundCamera
{
    /**
     * Positive steps move closer, negative ones away; fractions are allowed.
     *
     * @param ?Vec3 $anchor point on the ground plane that should keep its place on screen (the pointer)
     */
    public function zoomBy(float $steps, ?Vec3 $anchor = null): void;

    /** Move the view over the ground plane by this world offset. */
    public function pan(float $dx, float $dz): void;

    /** World height of the plane on which anchors and pan offsets are measured. */
    public function groundHeight(): float;
}
