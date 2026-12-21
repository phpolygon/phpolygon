<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Animation\PoseRig;
use PHPolygon\Component\SkinnedMeshRenderer;
use PHPolygon\Math\Mat4;

/**
 * A figure's rest pose fused into a few meshes ({@see HumanoidLayout::merged()}): one {@see MergedFigureGroup} per
 * material, plus the rest frame of every part under its layout name (`Head`, `Hand_0`, ...), the sockets a game
 * hangs a weapon, a hat or a garment on.
 *
 * Draw it as one entity per group, mesh = `$group->meshId`, material = `$group->materialId`, `castShadows` as given,
 * all at the figure's root transform. The figure cannot animate: for a walking, hauling or facing figure use the
 * flat parts of {@see HumanoidLayout::parts()} or merge it skinned.
 *
 * A skinned figure (`merged(..., skinned: true)`, {@see isSkinned()}) is the same bind pose with joint weights:
 * ONE entity with a {@see SkinnedMeshRenderer} ({@see skinnedRenderer()}) draws every group, and the pose comes from
 * a {@see \PHPolygon\Component\PosePlayer} on the {@see HumanoidRig} rig or a palette the game sets.
 */
final readonly class MergedFigure
{
    /**
     * @param list<MergedFigureGroup> $groups in order of first appearance of their material in the layout
     * @param array<string, FigurePart> $frames rest frame of each merged part by layout name
     */
    public function __construct(
        public array $groups,
        private array $frames,
        private ?FigureSkin $skin = null,
    ) {}

    /**
     * The rest frame of a part in the figure's local frame (position, rotation; scale is one). Parts the layout did
     * not produce (no material for their role, no face at a coarse detail level) have none.
     *
     * @throws \OutOfBoundsException for a part that is not in the figure
     */
    public function anchor(string $part): FigurePart
    {
        return $this->frames[$part] ?? throw new \OutOfBoundsException("MergedFigure: no part '{$part}'.");
    }

    public function has(string $part): bool
    {
        return isset($this->frames[$part]);
    }

    /** @return list<string> layout names of the merged parts, in layout order */
    public function partNames(): array
    {
        return array_keys($this->frames);
    }

    public function isSkinned(): bool
    {
        return $this->skin !== null;
    }

    /** The skeleton the groups are skinned to; null for an unskinned figure. */
    public function skin(): ?FigureSkin
    {
        return $this->skin;
    }

    /**
     * Registers every group mesh (idempotent): in the {@see \PHPolygon\Geometry\MeshRegistry}, or for a skinned
     * figure in the {@see \PHPolygon\Geometry\SkinnedMeshRegistry} with bounds that hold every pose.
     */
    public function register(): self
    {
        foreach ($this->groups as $group) {
            $group->register($this->skin);
        }

        return $this;
    }

    /**
     * The one component that draws a skinned figure: a part per group, mesh and material as the groups name them.
     * Attach it to the figure's root entity next to a Transform3D, and a `PosePlayer` (rig id, no bindings) to move it.
     *
     * @throws \LogicException for an unskinned figure
     */
    public function skinnedRenderer(): SkinnedMeshRenderer
    {
        if ($this->skin === null) {
            throw new \LogicException('MergedFigure: not skinned (use merged(..., skinned: true)).');
        }
        $renderer = new SkinnedMeshRenderer();
        foreach ($this->groups as $group) {
            $renderer->addPart($group->meshId, $group->materialId, $group->castShadows);
        }

        return $renderer;
    }

    /**
     * A rest frame of a part in the space of the joint it is rigged to, as a matrix: multiply it by
     * {@see HumanoidRig::jointMatrix()} of the current pose to get the part's frame under that pose (a weapon in the
     * hand, a hat on the head).
     *
     * @throws \OutOfBoundsException for a part that is not in the figure
     */
    public function jointAnchor(PoseRig $rig, string $part): Mat4
    {
        $joint = HumanoidRig::jointOf($part) ?? throw new \OutOfBoundsException("MergedFigure: part '{$part}' is not rigged.");
        $frame = $this->anchor($part);

        return HumanoidRig::inJointSpace($rig, $joint, [$frame->position, $frame->rotation]);
    }

    public function triangleCount(): int
    {
        $n = 0;
        foreach ($this->groups as $group) {
            $n += $group->triangleCount();
        }

        return $n;
    }

    public function vertexCount(): int
    {
        $n = 0;
        foreach ($this->groups as $group) {
            $n += $group->vertexCount();
        }

        return $n;
    }
}
