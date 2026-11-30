<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

use InvalidArgumentException;
use PHPolygon\Math\Vec3;

/**
 * Flat-shaded convex solids from their corner points: roof slabs, gable walls,
 * ramps, wedges. Every face keeps its own vertices (one per corner, fan
 * triangulated) with one flat normal pointing away from the inside; the winding
 * follows the normal, so the order the corners are listed in only has to go round
 * the face. UVs are zero - for untextured parts. For planar UVs or smooth shells
 * see {@see MeshAccumulator}.
 */
final class ConvexSolidMesh
{
    private function __construct() {}

    /**
     * The solid between two outlines with the same number of corners (at least
     * three), listed in the same order: the two caps and one quad per side. This
     * gives a sloped sheet or a gable its thickness. Outlines may have coinciding
     * corners; a face without area is left out.
     *
     * @param list<Vec3> $top
     * @param list<Vec3> $bottom
     */
    public static function prism(array $top, array $bottom): MeshData
    {
        $count = count($top);
        if ($count < 3 || count($bottom) !== $count) {
            throw new InvalidArgumentException('ConvexSolidMesh: a prism needs two outlines with the same number of corners, at least three.');
        }
        $faces = [$top, $bottom];
        for ($i = 0; $i < $count; $i++) {
            $next = ($i + 1) % $count;
            $faces[] = [$top[$i], $bottom[$i], $bottom[$next], $top[$next]];
        }
        $middle = new Vec3(0.0, 0.0, 0.0);
        $share = 1.0 / (2 * $count);
        foreach ([...$top, ...$bottom] as $point) {
            $middle = $middle->add($point->mul($share));
        }

        return self::generate($faces, $middle);
    }

    /**
     * The faces of a convex solid; the normals point away from $inside, a point
     * within it.
     *
     * @param list<list<Vec3>> $faces each a planar outline
     */
    public static function generate(array $faces, Vec3 $inside): MeshData
    {
        $vertices = [];
        $normals = [];
        $uvs = [];
        $indices = [];
        $base = 0;
        foreach ($faces as $face) {
            $count = count($face);
            // Newell normal, so a quad with coinciding corners still has one.
            [$nx, $ny, $nz] = [0.0, 0.0, 0.0];
            $centre = new Vec3(0.0, 0.0, 0.0);
            for ($i = 0; $i < $count; $i++) {
                $a = $face[$i];
                $b = $face[($i + 1) % $count];
                $nx += ($a->y - $b->y) * ($a->z + $b->z);
                $ny += ($a->z - $b->z) * ($a->x + $b->x);
                $nz += ($a->x - $b->x) * ($a->y + $b->y);
                $centre = $centre->add($a->mul(1.0 / $count));
            }
            $length = sqrt($nx * $nx + $ny * $ny + $nz * $nz);
            if ($length < 1e-9) {
                continue;
            }
            $normal = new Vec3($nx / $length, $ny / $length, $nz / $length);
            $out = $centre->sub($inside);
            if ($normal->x * $out->x + $normal->y * $out->y + $normal->z * $out->z < 0.0) {
                $normal = $normal->mul(-1.0);
                $face = array_reverse($face);
            }
            foreach ($face as $point) {
                array_push($vertices, $point->x, $point->y, $point->z);
                array_push($normals, $normal->x, $normal->y, $normal->z);
                array_push($uvs, 0.0, 0.0);
            }
            for ($i = 1; $i < $count - 1; $i++) {
                array_push($indices, $base, $base + $i, $base + $i + 1);
            }
            $base += $count;
        }

        return new MeshData($vertices, $normals, $uvs, $indices);
    }
}
