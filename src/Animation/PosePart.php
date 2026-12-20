<?php

declare(strict_types=1);

namespace PHPolygon\Animation;

use PHPolygon\Math\Vec3;

/**
 * The part a joint of a {@see PoseDocument} moves: registry ids of mesh and material and
 * where the mesh origin sits relative to the joint (in the joint's frame).
 */
final readonly class PosePart
{
    public Vec3 $offset;

    public function __construct(public string $meshId, public string $materialId, ?Vec3 $offset = null)
    {
        $this->offset = $offset ?? Vec3::zero();
    }
}
