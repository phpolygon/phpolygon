<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\ECS\ComponentInterface;

/**
 * The component that steers a character's view, implemented by the game's camera
 * or look controller. It sits on the same entity as the Transform3D and the
 * CharacterController3D that {@see \PHPolygon\System\FirstPersonBodySystem} follows.
 */
interface BodyDriverInterface extends ComponentInterface
{
    /** View yaw in radians (0 = facing -Z). */
    public function bodyYaw(): float;

    /** View pitch in radians (positive = up). */
    public function bodyPitch(): float;
}
