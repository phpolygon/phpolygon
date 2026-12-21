<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/**
 * A figure's rest pose fused into a few meshes ({@see HumanoidLayout::merged()}): one {@see MergedFigureGroup} per
 * material, plus the rest frame of every part under its layout name (`Head`, `Hand_0`, ...), the sockets a game
 * hangs a weapon, a hat or a garment on.
 *
 * Draw it as one entity per group, mesh = `$group->meshId`, material = `$group->materialId`, `castShadows` as given,
 * all at the figure's root transform. The figure cannot animate: for a walking, hauling or facing figure use the
 * flat parts of {@see HumanoidLayout::parts()}.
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

    /** Registers every group mesh in the {@see \PHPolygon\Geometry\MeshRegistry} (idempotent). */
    public function register(): self
    {
        foreach ($this->groups as $group) {
            $group->register();
        }

        return $this;
    }

    public function triangleCount(): int
    {
        $n = 0;
        foreach ($this->groups as $group) {
            $n += $group->triangleCount();
        }

        return $n;
    }
}
