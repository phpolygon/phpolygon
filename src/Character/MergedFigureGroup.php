<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;

/**
 * One mesh of a merged figure: every part of one material (and shadow flag), in the figure's local frame (sole
 * plane y = 0, facing +Z), drawn with an identity transform under the figure's root.
 *
 * The mesh id is content-addressed (a hash of the geometry), so a figure with another arm pose, spec, detail level
 * or authored asset gets another id, the same figure the same one, and a registered id never holds stale geometry.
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
    ) {}

    /** @param list<string> $parts */
    public static function fromPacked(string $idPrefix, string $materialId, bool $castShadows, array $parts, string $packed): self
    {
        return new self($idPrefix . '_fig_' . substr(hash('xxh128', $packed), 0, 16), $materialId, $castShadows, $parts, $packed);
    }

    /** The mesh as PHP arrays (the costly direction, see {@see PackedMeshData}). */
    public function mesh(): MeshData
    {
        return PackedMeshData::unpack($this->packed)->toMeshData();
    }

    public function triangleCount(): int
    {
        return intdiv(PackedMeshData::unpack($this->packed)->indexCount, 3);
    }

    /** Registers the mesh under {@see $meshId} unless that id (and so this very geometry) is already there. */
    public function register(): void
    {
        if (!MeshRegistry::has($this->meshId)) {
            MeshRegistry::register($this->meshId, $this->mesh());
        }
    }
}
