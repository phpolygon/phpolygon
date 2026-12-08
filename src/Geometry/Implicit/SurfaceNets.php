<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Implicit;

use PHPolygon\Geometry\MeshData;
use PHPolygon\Runtime\PerfProfiler;

/**
 * Extract the zero surface of a {@see DistanceGrid} as a triangle mesh
 * (naive surface nets): one vertex in every lattice cell the surface crosses,
 * one quad around every lattice edge that changes sign. The result is closed
 * wherever the field's inside does not touch the lattice border, evenly meshed
 * (reduce it with {@see \PHPolygon\Geometry\MeshDecimator}) and wound like
 * {@see \PHPolygon\Geometry\LatheMesh}.
 */
final class SurfaceNets
{
    public static function generate(DistanceGrid $grid): MeshData
    {
        return PerfProfiler::section('mesh.generate.surface_nets', static fn(): MeshData => self::generateImpl($grid));
    }

    private static function generateImpl(DistanceGrid $grid): MeshData
    {
        [$nx, $ny, $nz] = [$grid->nx, $grid->ny, $grid->nz];
        $values = $grid->values();
        $outside = DistanceGrid::OUTSIDE;
        $slab = $nx * $ny;

        // Every cell with a corner inside is a candidate.
        $cells = [];
        foreach ($values as $index => $d) {
            if ($d >= 0.0) {
                continue;
            }
            $i = $index % $nx;
            $j = intdiv($index, $nx) % $ny;
            $k = intdiv($index, $slab);
            for ($dk = -1; $dk <= 0; $dk++) {
                for ($dj = -1; $dj <= 0; $dj++) {
                    for ($di = -1; $di <= 0; $di++) {
                        $ci = $i + $di;
                        $cj = $j + $dj;
                        $ck = $k + $dk;
                        if ($ci >= 0 && $cj >= 0 && $ck >= 0 && $ci < $nx - 1 && $cj < $ny - 1 && $ck < $nz - 1) {
                            $cells[($ck * $ny + $cj) * $nx + $ci] = true;
                        }
                    }
                }
            }
        }
        ksort($cells);

        $edges = [[0, 1], [2, 3], [4, 5], [6, 7], [0, 2], [1, 3], [4, 6], [5, 7], [0, 4], [1, 5], [2, 6], [3, 7]];
        $corner = [0, 1, $nx, $nx + 1, $slab, $slab + 1, $slab + $nx, $slab + $nx + 1];
        $vertexOf = [];
        $vertices = [];
        foreach ($cells as $cell => $_) {
            $d = [];
            foreach ($corner as $offset) {
                $d[] = $values[$cell + $offset] ?? $outside;
            }
            $sx = 0.0;
            $sy = 0.0;
            $sz = 0.0;
            $crossings = 0;
            foreach ($edges as [$a, $b]) {
                if (($d[$a] < 0.0) === ($d[$b] < 0.0)) {
                    continue;
                }
                $f = $d[$a] / ($d[$a] - $d[$b]);
                $sx += ($a & 1) + $f * (($b & 1) - ($a & 1));
                $sy += (($a >> 1) & 1) + $f * ((($b >> 1) & 1) - (($a >> 1) & 1));
                $sz += (($a >> 2) & 1) + $f * ((($b >> 2) & 1) - (($a >> 2) & 1));
                $crossings++;
            }
            if ($crossings === 0) {
                continue;
            }
            $vertexOf[$cell] = intdiv(count($vertices), 3);
            array_push(
                $vertices,
                $grid->origin->x + ($cell % $nx + $sx / $crossings) * $grid->cell,
                $grid->origin->y + (intdiv($cell, $nx) % $ny + $sy / $crossings) * $grid->cell,
                $grid->origin->z + (intdiv($cell, $slab) + $sz / $crossings) * $grid->cell,
            );
        }

        // One quad per sign-changing lattice edge, between the four cells around it.
        $indices = [];
        $axes = [[1, $nx, $slab], [$nx, $slab, 1], [$slab, 1, $nx]];
        foreach ($axes as [$step, $u, $v]) {
            // The edges along this axis with at least one end inside (one axis at
            // a time keeps the memory of a fine lattice small).
            $candidates = [];
            foreach ($values as $index => $d) {
                if ($d < 0.0) {
                    $candidates[$index] = true;
                    $candidates[$index - $step] = true;
                }
            }
            ksort($candidates);
            foreach ($candidates as $index => $_) {
                if ($index < 0) {
                    continue;
                }
                $a = $values[$index] ?? $outside;
                $b = $values[$index + $step] ?? $outside;
                if (($a < 0.0) === ($b < 0.0)) {
                    continue;
                }
                $q = [$index - $u - $v, $index - $v, $index, $index - $u];
                if (!isset($vertexOf[$q[0]], $vertexOf[$q[1]], $vertexOf[$q[2]], $vertexOf[$q[3]])) {
                    continue;
                }
                [$p0, $p1, $p2, $p3] = [$vertexOf[$q[0]], $vertexOf[$q[1]], $vertexOf[$q[2]], $vertexOf[$q[3]]];
                // LatheMesh winding: (b−a)×(c−a) points inward.
                if ($a < 0.0) {
                    array_push($indices, $p0, $p2, $p1, $p0, $p3, $p2);
                } else {
                    array_push($indices, $p0, $p1, $p2, $p0, $p2, $p3);
                }
            }
        }

        $count = intdiv(count($vertices), 3);

        return (new MeshData($vertices, array_fill(0, $count * 3, 0.0), array_fill(0, $count * 2, 0.0), $indices))
            ->withSmoothNormals();
    }
}
