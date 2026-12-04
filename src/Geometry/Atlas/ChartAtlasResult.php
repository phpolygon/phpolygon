<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Atlas;

/**
 * A mesh with UVs. Every attribute of the source mesh is carried over with {@see self::$remap}:
 * atlas vertex i is source vertex remap[i]. Triangles keep their order and winding.
 *
 * The texel with column x and row y has its centre at uv ((x + 0.5) / width, (y + 0.5) / height).
 */
final readonly class ChartAtlasResult
{
    /**
     * @param int $width page width in texels
     * @param int $height page height in texels
     * @param float $density texels per unit of length in the projection planes
     * @param float $requestedDensity what was asked for; larger than $density only where the
     *                                largest page forced it down
     * @param list<int> $remap source vertex of every atlas vertex
     * @param list<float> $uvs u, v per atlas vertex
     * @param list<int> $indices triangles over the atlas vertices
     * @param list<int> $axes facing of every atlas vertex's chart: axis * 2, plus 1 for the negative direction
     * @param list<int> $faceAxis the same per triangle
     * @param list<int> $faceChart chart of every triangle, 0 .. chartCount - 1
     * @param int $chartCount number of charts
     * @param float $coverage projected area of all triangles as a share of the page
     */
    public function __construct(
        public int $width,
        public int $height,
        public float $density,
        public float $requestedDensity,
        public array $remap,
        public array $uvs,
        public array $indices,
        public array $axes,
        public array $faceAxis,
        public array $faceChart,
        public int $chartCount,
        public float $coverage,
    ) {
    }
}
