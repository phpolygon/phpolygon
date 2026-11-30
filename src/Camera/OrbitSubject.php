<?php

declare(strict_types=1);

namespace PHPolygon\Camera;

use InvalidArgumentException;
use PHPolygon\Math\Rect;
use PHPolygon\Math\Vec3;

/**
 * What an {@see OrbitCamera} frames: an axis-aligned box standing on the ground
 * plane. Its footprint is `center` +- `halfX` / `halfZ`, it reaches `rise` above
 * the plane; `margin` widens the footprint (room for labels around it). Only x and
 * z of the centre count - the height of the plane belongs to the camera
 * ({@see OrbitCamera::setGroundHeight()}).
 */
final class OrbitSubject
{
    public readonly Vec3 $center;

    /** @param ?float $homeYaw yaw of the framed view in degrees; null keeps the camera's yaw */
    public function __construct(
        Vec3 $center,
        public readonly float $halfX,
        public readonly float $halfZ,
        public readonly float $rise = 0.0,
        public readonly float $margin = 0.0,
        public readonly ?float $homeYaw = null,
    ) {
        foreach (['halfX' => $halfX, 'halfZ' => $halfZ, 'rise' => $rise, 'margin' => $margin] as $name => $value) {
            if (!is_finite($value) || $value < 0.0) {
                throw new InvalidArgumentException("OrbitSubject {$name} must be a finite number >= 0, got {$value}.");
            }
        }
        $this->center = clone $center;
    }

    /**
     * The footprint widened by `$reach` on every side, as bounds for the view centre
     * ({@see OrbitCamera::setBounds()}): Rect x is world x, Rect y is world z. The
     * margin is not included.
     */
    public function groundBounds(float $reach = 0.0): Rect
    {
        return new Rect(
            $this->center->x - $this->halfX - $reach,
            $this->center->z - $this->halfZ - $reach,
            2.0 * ($this->halfX + $reach),
            2.0 * ($this->halfZ + $reach),
        );
    }
}
