<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

use InvalidArgumentException;
use PHPolygon\Runtime\PerfProfiler;

/**
 * A latitude zone of a sphere: the band between two latitudes, centred at the origin, +Y is the
 * pole axis. Meant as a surface to paint on (text, status bands on a globe).
 *
 *  - Latitudes are radians, 0 = equator, +PI/2 = the +Y pole. `$latFrom` is row 0 and `$latTo` the
 *    last row; either order is fine (from > to runs the rows downwards).
 *  - `$offset` pushes the zone outward along the normals (a shell floating above the sphere).
 *    The normals stay those of the sphere.
 *  - UVs: `u = 1 - j / segments` (seen from outside, text runs left to right = u rising, so it
 *    reads correctly, not mirrored), `v = row / rows` (0 at `$latFrom`, 1 at `$latTo`).
 *  - Normals point outward, the winding is counter-clockwise seen from outside (the engine's
 *    front-facing convention); there are no back faces.
 *  - The seam column is duplicated (`segments + 1` columns): same position, u = 1 and u = 0.
 *  - A pole row collapses to a point; the degenerate triangle of each cell on it is left out, so
 *    a zone touching a pole has `segments` triangles less per pole.
 *
 * Counts: `(rows + 1) * (segments + 1)` vertices, `2 * rows * segments` triangles (minus
 * `segments` per pole row). Pure and deterministic: the same arguments give the same arrays.
 */
class SphereZoneMesh
{
    private const POLE_EPSILON = 1e-9;

    public static function generate(
        float $radius,
        float $latFrom,
        float $latTo,
        int $rows,
        int $segments,
        float $offset = 0.0,
    ): MeshData {
        return PerfProfiler::section('mesh.generate.sphere_zone', static fn(): MeshData
            => self::generateImpl($radius, $latFrom, $latTo, $rows, $segments, $offset));
    }

    private static function generateImpl(
        float $radius,
        float $latFrom,
        float $latTo,
        int $rows,
        int $segments,
        float $offset,
    ): MeshData {
        $half = M_PI / 2.0 + 1e-12;
        if ($radius + $offset <= 0.0 || $radius <= 0.0) {
            throw new InvalidArgumentException('SphereZoneMesh: radius + offset must be positive');
        }
        if ($rows < 1 || $segments < 3) {
            throw new InvalidArgumentException('SphereZoneMesh: needs rows >= 1 and segments >= 3');
        }
        if (abs($latFrom) > $half || abs($latTo) > $half) {
            throw new InvalidArgumentException('SphereZoneMesh: latitudes must lie within -PI/2 .. PI/2');
        }
        if ($latFrom === $latTo) {
            throw new InvalidArgumentException('SphereZoneMesh: latFrom and latTo must differ');
        }

        $shell = $radius + $offset;
        $stride = $segments + 1;

        // One cos/sin per column, shared by all rows; the seam column reuses column 0 exactly.
        $cosTheta = [];
        $sinTheta = [];
        for ($j = 0; $j <= $segments; $j++) {
            $theta = 2.0 * M_PI * ($j % $segments) / $segments;
            $cosTheta[$j] = cos($theta);
            $sinTheta[$j] = sin($theta);
        }

        $vertices = [];
        $normals = [];
        $uvs = [];
        $poleRow = [];
        for ($i = 0; $i <= $rows; $i++) {
            $lat = $latFrom + ($latTo - $latFrom) * $i / $rows;
            $cosLat = cos($lat);
            $sinLat = sin($lat);
            if (abs($cosLat) < self::POLE_EPSILON) {
                $cosLat = 0.0;
                $sinLat = $sinLat > 0.0 ? 1.0 : -1.0;
            }
            $poleRow[$i] = $cosLat === 0.0;

            for ($j = 0; $j <= $segments; $j++) {
                $x = $cosLat * $cosTheta[$j];
                $y = $sinLat;
                $z = $cosLat * $sinTheta[$j];

                $vertices[] = $shell * $x;
                $vertices[] = $shell * $y;
                $vertices[] = $shell * $z;
                $normals[] = $x;
                $normals[] = $y;
                $normals[] = $z;
                $uvs[] = 1.0 - (float) $j / $segments;
                $uvs[] = (float) $i / $rows;
            }
        }

        // At a point of the +X axis, d(lat) x d(theta) points outward when lat rises; for a zone
        // whose rows run downwards the two edges swap.
        $rising = $latTo > $latFrom;
        $indices = [];
        for ($i = 0; $i < $rows; $i++) {
            for ($j = 0; $j < $segments; $j++) {
                $a = $i * $stride + $j;   // (row i, column j)
                $b = $a + $stride;        // (row i + 1, column j)
                $c = $a + 1;              // (row i, column j + 1)
                $d = $b + 1;              // (row i + 1, column j + 1)

                // Triangle A = (a, b, c), triangle B = (b, d, c) for rising rows; mirrored otherwise.
                // A collapses where a and c share a pole row, B where b and d do.
                if (!$poleRow[$i]) {
                    if ($rising) {
                        array_push($indices, $a, $b, $c);
                    } else {
                        array_push($indices, $a, $c, $b);
                    }
                }
                if (!$poleRow[$i + 1]) {
                    if ($rising) {
                        array_push($indices, $b, $d, $c);
                    } else {
                        array_push($indices, $b, $c, $d);
                    }
                }
            }
        }

        return new MeshData($vertices, $normals, $uvs, $indices);
    }
}
