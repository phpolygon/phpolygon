<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Geometry\PackedSkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshRegistry;

/**
 * One mesh of a merged figure: every part of one material (and shadow flag), in the figure's local frame (sole
 * plane y = 0, facing +Z), drawn with an identity transform under the figure's root.
 *
 * The mesh id is content-addressed (a hash of the geometry), so a figure with another arm pose, spec, detail level
 * or authored asset gets another id, the same figure the same one, and a registered id never holds stale geometry.
 *
 * A skinned group ({@see fromSkinned()}) carries the joint and weight streams too and has its own id family
 * (`<prefix>_skin_<hash>`, the hash covering the skeleton as well); it lives in the
 * {@see SkinnedMeshRegistry}, not in the {@see MeshRegistry}.
 */
final readonly class MergedFigureGroup
{
    /**
     * @param list<string> $parts names of the layout parts in this mesh
     */
    private function __construct(
        public string $meshId,
        public string $materialId,
        public bool $castShadows,
        public array $parts,
        public string $packed,
        public ?string $joints = null,
        public ?string $weights = null,
    ) {}

    /** @param list<string> $parts */
    public static function fromPacked(string $idPrefix, string $materialId, bool $castShadows, array $parts, string $packed): self
    {
        return new self($idPrefix . '_fig_' . substr(hash('xxh128', $packed), 0, 16), $materialId, $castShadows, $parts, $packed);
    }

    /**
     * @param list<string> $parts
     * @param string $joints 4 joint bytes per vertex
     * @param string $weights 4 float32 weights per vertex
     */
    public static function fromSkinned(string $idPrefix, string $materialId, bool $castShadows, array $parts, string $packed, string $joints, string $weights, FigureSkin $skin): self
    {
        $hash = hash('xxh128', $packed . "\0" . $joints . "\0" . $weights . "\0" . serialize([$skin->jointNames, $skin->inverseBind]));

        return new self($idPrefix . '_skin_' . substr($hash, 0, 16), $materialId, $castShadows, $parts, $packed, $joints, $weights);
    }

    public function isSkinned(): bool
    {
        return $this->joints !== null;
    }

    /** The mesh as PHP arrays (the costly direction, see {@see PackedMeshData}); for a skinned group the bind pose. */
    public function mesh(): MeshData
    {
        return PackedMeshData::unpack($this->packed)->toMeshData();
    }

    public function triangleCount(): int
    {
        return intdiv(PackedMeshData::unpack($this->packed)->indexCount, 3);
    }

    public function vertexCount(): int
    {
        return PackedMeshData::unpack($this->packed)->vertexCount;
    }

    /**
     * The group as a packed skinned mesh on the skeleton of $skin.
     *
     * @throws \LogicException for a group that was merged without a skin
     */
    public function skinnedMesh(FigureSkin $skin): PackedSkinnedMeshData
    {
        if ($this->joints === null || $this->weights === null) {
            throw new \LogicException('MergedFigureGroup: this group was merged without a skin (use merged(..., skinned: true)).');
        }

        return new PackedSkinnedMeshData(PackedMeshData::unpack($this->packed), $this->joints, $this->weights, $skin->jointNames, $skin->inverseBind);
    }

    /**
     * Registers the mesh under {@see $meshId} unless that id (and so this very geometry) is already there: in the
     * {@see SkinnedMeshRegistry} for a skinned group (with $skin and its pose-proof bounds), else in the
     * {@see MeshRegistry}.
     */
    public function register(?FigureSkin $skin = null): void
    {
        if ($this->joints !== null) {
            if ($skin === null) {
                throw new \LogicException('MergedFigureGroup: a skinned group needs its FigureSkin to register.');
            }
            if (!SkinnedMeshRegistry::has($this->meshId)) {
                SkinnedMeshRegistry::registerPacked($this->meshId, $this->skinnedMesh($skin), $skin->bounds);
            }

            return;
        }
        if (!MeshRegistry::has($this->meshId)) {
            MeshRegistry::register($this->meshId, $this->mesh());
        }
    }
}
