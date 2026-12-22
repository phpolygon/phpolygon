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

    /** @var array<string, string> palette bytes by {@see SkinnedPartPoses::$cacheKey} */
    private array $cache = [];

    private int $builds = 0;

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
            $key = $poses->cacheKey;
            if ($key === null) {
                ++$this->builds;
                $palette = $this->palette->palette($poses->parts);
            } else {
                $palette = $this->cache[$key] ??= $this->build($poses->parts);
            }
            $entity->get(SkinnedMeshRenderer::class)->setPalette($palette);
            $poses->dirty = false;
        }
    }

    /** How many palettes were built (cache hits are not counted). */
    public function builds(): int
    {
        return $this->builds;
    }

    /** @param array<string, array{0: \PHPolygon\Math\Vec3, 1: \PHPolygon\Math\Quaternion}> $parts */
    private function build(array $parts): string
    {
        ++$this->builds;

        return $this->palette->palette($parts);
    }
}
