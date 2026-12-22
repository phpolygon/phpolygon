<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Animation\PoseRig;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Turns the part poses a flat-part figure is driven with (`part name => [position, rotation]` in the figure's root
 * frame, see {@see HumanoidGait::pose()}) into the packed bone palette for
 * {@see \PHPolygon\Component\SkinnedMeshRenderer::setPalette()} ({@see HumanoidRig::poseFromParts()}). Parts the rig has
 * no joint for (props, contact shadow) are ignored; joints without a part stay at rest. Equal poses give equal bytes,
 * which the renderer shares on the GPU.
 */
final class PartPosePalette
{
    public function __construct(
        private readonly HumanoidSpec $spec,
        private readonly FigureSkin $skin,
        private readonly PoseRig $rig,
    ) {
    }

    /** @param array<string, array{0: Vec3, 1: Quaternion}> $parts */
    public function palette(array $parts): string
    {
        $raw = HumanoidRig::poseFromParts($this->spec, $this->rig, $parts)->raw();

        return SkinnedMeshData::packPalette(
            SkinnedMeshData::paletteFor($this->rig, $raw, $this->skin->jointNames, $this->skin->inverseBind),
        );
    }
}
