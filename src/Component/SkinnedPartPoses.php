<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Where the pose systems put the part poses of a skinned figure. A flat-part figure has one entity per part and
 * {@see \PHPolygon\System\HumanoidWalkSystem} / {@see \PHPolygon\System\HumanoidSocialRigSystem} write each part's
 * transform; a figure that is ONE entity with a {@see SkinnedMeshRenderer} has no part entities, so these systems write
 * the same `part name => [position, rotation]` (root frame) here instead, and
 * {@see \PHPolygon\System\SkinnedPartPoseSystem} turns them into the bone palette.
 *
 * The poses accumulate: a part keeps its last pose until a system writes another one. Runtime state only, attached by
 * whoever builds the figure.
 */
class SkinnedPartPoses extends AbstractComponent
{
    /** @var array<string, array{0: Vec3, 1: Quaternion}> */
    public array $parts = [];

    /** True while `$parts` changed since the palette was last built. */
    public bool $dirty = false;

    /**
     * Names the pose when it is a pure function of a quantised stride (the walk system's own output and nothing
     * else): figures with the same key have the same palette, so {@see \PHPolygon\System\SkinnedPartPoseSystem}
     * builds it once. Null when anything else shaped the pose (grips, head turns, gestures).
     */
    public ?string $cacheKey = null;

    /** @param array<string, array{0: Vec3, 1: Quaternion}> $poses */
    public function write(array $poses): void
    {
        foreach ($poses as $name => $pose) {
            $this->parts[$name] = $pose;
        }
        if ($poses !== []) {
            $this->dirty = true;
        }
    }
}
