<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Animation\PoseRig;
use PHPolygon\Character\FigureSkin;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Character\PartPosePalette;
use PHPolygon\Component\SkinnedMeshRenderer;
use PHPolygon\Component\SkinnedPartPoses;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;

/**
 * Builds the bone palette of every skinned figure whose {@see SkinnedPartPoses} changed, from the part poses the pose
 * systems wrote ({@see HumanoidWalkSystem}, {@see HumanoidSocialRigSystem}). Register it after the last of them and
 * before the render systems.
 */
class SkinnedPartPoseSystem extends AbstractSystem
{
    private readonly PartPosePalette $palette;

    public function __construct(HumanoidSpec $spec, FigureSkin $skin, PoseRig $rig)
    {
        $this->palette = new PartPosePalette($spec, $skin, $rig);
    }

    public function update(World $world, float $dt): void
    {
        foreach ($world->query(SkinnedPartPoses::class, SkinnedMeshRenderer::class) as $entity) {
            $poses = $entity->get(SkinnedPartPoses::class);
            if (!$poses->dirty) {
                continue;
            }
            $entity->get(SkinnedMeshRenderer::class)->setPalette($this->palette->palette($poses->parts));
            $poses->dirty = false;
        }
    }
}
