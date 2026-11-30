<?php

declare(strict_types=1);

namespace PHPolygon\Physics;

/**
 * The collider triangles of one cell of a {@see CellColliderGrid}, packed until the first query needs them and indexed
 * (bucket grid on XZ) after that.
 *
 * @internal
 */
final class TriangleCell
{
    public bool $built = false;

    /** @var list<float> 9 floats per triangle (ax ay az bx by bz cx cy cz), once built */
    public array $tri = [];

    /** @var array<int, list<int>> bucket => triangle indices */
    public array $buckets = [];

    /** @var list<int> triangles too large for the bucket grid, tested by every query */
    public array $large = [];

    public float $minX = 0.0;
    public float $minY = 0.0;
    public float $minZ = 0.0;
    public float $maxX = 0.0;
    public float $maxY = 0.0;
    public float $maxZ = 0.0;

    /** Buckets along x and z. */
    public int $width = 1;
    public int $depth = 1;

    /**
     * @param string $packed `count * 36` bytes of f32 (three vertices of xyz per triangle); emptied once built
     */
    public function __construct(
        public string $packed,
        public readonly int $count,
    ) {}
}
