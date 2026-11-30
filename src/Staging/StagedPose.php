<?php

declare(strict_types=1);

namespace PHPolygon\Staging;

use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/** The local pose a {@see StagedDriver} computed for a mover. */
final readonly class StagedPose
{
    public function __construct(
        public Vec3 $position,
        public Quaternion $rotation,
    ) {
    }
}
