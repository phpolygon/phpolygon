<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

use PHPolygon\Runtime\PerfProfiler;

/**
 * Reduce a mesh to a triangle budget by quadric-error edge collapses: edges in
 * flat areas go first, curvature and silhouettes stay. Unlike
 * {@see MeshSimplifier::cluster()} (a fast, coarse proxy for the distance) the
 * result keeps the topology and is fit to be seen close up.
 *
 * Meant for closed, welded, single-material surfaces such as
 * {@see Implicit\SurfaceNets} output. UVs of the surviving vertex are kept,
 * normals are recomputed smooth. Deterministic.
 */
final class MeshDecimator
{
    public static function decimate(MeshData $mesh, int $targetTriangles): MeshData
    {
        return PerfProfiler::section('mesh.decimate', static fn(): MeshData
            => self::decimateImpl($mesh, max(4, $targetTriangles)));
    }

    private static function decimateImpl(MeshData $mesh, int $target): MeshData
    {
        if ($mesh->triangleCount() <= $target) {
            return $mesh;
        }
        if ($mesh->vertexCount() >= 1 << 21) {
            throw new \InvalidArgumentException('MeshDecimator: at most 2^21 vertices');
        }
        /** @var array<int, array<int, float>> $p vertex => x, y, z */
        $p = array_chunk($mesh->vertices, 3);
        /** @var array<int, array<int, int>> $faces three corners, empty once collapsed */
        $faces = array_chunk($mesh->indices, 3);
        $alive = count($faces);

        /** @var array<int, array<int, true>> $around vertex => faces */
        $around = [];
        /** @var array<int, array<int, float>> $quadric */
        $quadric = [];
        foreach ($p as $v => $_) {
            $quadric[$v] = array_fill(0, 10, 0.0);
            $around[$v] = [];
        }
        foreach ($faces as $f => [$a, $b, $c]) {
            [$nx, $ny, $nz, $area] = self::plane($p[$a], $p[$b], $p[$c]);
            $d = -($nx * $p[$a][0] + $ny * $p[$a][1] + $nz * $p[$a][2]);
            $k = [$nx * $nx, $nx * $ny, $nx * $nz, $nx * $d, $ny * $ny, $ny * $nz, $ny * $d, $nz * $nz, $nz * $d, $d * $d];
            foreach ([$a, $b, $c] as $v) {
                $around[$v][$f] = true;
                for ($i = 0; $i < 10; $i++) {
                    $quadric[$v][$i] += $k[$i] * $area;
                }
            }
        }

        // Queue entries are one integer (vertex a, vertex b, their stamps) to
        // keep the memory of a dense input small.
        $stamp = array_fill(0, count($p), 0);
        /** @var \SplPriorityQueue<float, int> $queue */
        $queue = new \SplPriorityQueue();
        $push = static function (int $a, int $b) use (&$p, &$quadric, &$stamp, $queue): void {
            [$cost] = self::collapse($quadric[$a], $quadric[$b], $p[$a], $p[$b]);
            $queue->insert(($a << 42) | ($b << 21) | (($stamp[$a] + $stamp[$b]) & 0x1FFFFF), -$cost);
        };

        // Each edge of a closed surface is walked once in either direction.
        foreach ($faces as [$a, $b, $c]) {
            foreach ([[$a, $b], [$b, $c], [$c, $a]] as [$u, $v]) {
                if ($u < $v) {
                    $push($u, $v);
                }
            }
        }

        while ($alive > $target && !$queue->isEmpty()) {
            /** @var int $edge */
            $edge = $queue->extract();
            $a = $edge >> 42;
            $b = ($edge >> 21) & 0x1FFFFF;
            if ((($stamp[$a] + $stamp[$b]) & 0x1FFFFF) !== ($edge & 0x1FFFFF) || $around[$a] === [] || $around[$b] === []) {
                continue;
            }
            [, $at] = self::collapse($quadric[$a], $quadric[$b], $p[$a], $p[$b]);
            $shared = array_intersect_key($around[$a], $around[$b]);
            // Link condition: the two ends may only share the corners opposite
            // this edge, otherwise the collapse pinches the surface.
            $neighboursA = self::neighbours($a, $around, $faces);
            $neighboursB = self::neighbours($b, $around, $faces);
            if (count(array_intersect_key($neighboursA, $neighboursB)) !== count($shared)) {
                continue;
            }
            // No remaining triangle may flip over.
            foreach ([$a, $b] as $end) {
                foreach ($around[$end] as $f => $_) {
                    if (isset($shared[$f])) {
                        continue;
                    }
                    $tri = $faces[$f];
                    $before = self::plane($p[$tri[0]], $p[$tri[1]], $p[$tri[2]]);
                    $after = self::plane(
                        $tri[0] === $end ? $at : $p[$tri[0]],
                        $tri[1] === $end ? $at : $p[$tri[1]],
                        $tri[2] === $end ? $at : $p[$tri[2]],
                    );
                    if ($before[0] * $after[0] + $before[1] * $after[1] + $before[2] * $after[2] < 0.2) {
                        continue 3;
                    }
                }
            }

            $p[$a] = $at;
            for ($i = 0; $i < 10; $i++) {
                $quadric[$a][$i] += $quadric[$b][$i];
            }
            foreach ($shared as $f => $_) {
                foreach ($faces[$f] as $v) {
                    unset($around[$v][$f]);
                }
                $faces[$f] = [];
                $alive--;
            }
            foreach ($around[$b] as $f => $_) {
                foreach ($faces[$f] as $slot => $v) {
                    if ($v === $b) {
                        $faces[$f][$slot] = $a;
                    }
                }
                $around[$a][$f] = true;
            }
            $around[$b] = [];
            $stamp[$a]++;
            $stamp[$b]++;
            foreach (self::neighbours($a, $around, $faces) as $v => $_) {
                $push($a, $v);
            }
        }

        $remap = [];
        $vertices = [];
        $uvs = [];
        $indices = [];
        foreach ($faces as $tri) {
            if ($tri === []) {
                continue;
            }
            foreach ($tri as $v) {
                if (!isset($remap[$v])) {
                    $remap[$v] = count($remap);
                    array_push($vertices, $p[$v][0], $p[$v][1], $p[$v][2]);
                    array_push($uvs, $mesh->uvs[$v * 2] ?? 0.0, $mesh->uvs[$v * 2 + 1] ?? 0.0);
                }
                $indices[] = $remap[$v];
            }
        }

        return (new MeshData($vertices, array_fill(0, count($vertices), 0.0), $uvs, $indices))->withSmoothNormals();
    }

    /**
     * Cost of collapsing the edge between two vertices and the point the
     * merged vertex goes to (the better of the midpoint and the two ends).
     *
     * @param array<int, float> $qa
     * @param array<int, float> $qb
     * @param array<int, float> $pa
     * @param array<int, float> $pb
     * @return array{float, array<int, float>}
     */
    private static function collapse(array $qa, array $qb, array $pa, array $pb): array
    {
        $q = [];
        for ($i = 0; $i < 10; $i++) {
            $q[] = $qa[$i] + $qb[$i];
        }
        $best = INF;
        $at = $pa;
        foreach ([[($pa[0] + $pb[0]) / 2.0, ($pa[1] + $pb[1]) / 2.0, ($pa[2] + $pb[2]) / 2.0], $pa, $pb] as $c) {
            [$x, $y, $z] = $c;
            $cost = $q[0] * $x * $x + 2.0 * $q[1] * $x * $y + 2.0 * $q[2] * $x * $z + 2.0 * $q[3] * $x
                + $q[4] * $y * $y + 2.0 * $q[5] * $y * $z + 2.0 * $q[6] * $y
                + $q[7] * $z * $z + 2.0 * $q[8] * $z + $q[9];
            if ($cost < $best) {
                $best = $cost;
                $at = $c;
            }
        }
        // A little weight on length keeps the triangles from turning into slivers.
        $length = ($pa[0] - $pb[0]) ** 2 + ($pa[1] - $pb[1]) ** 2 + ($pa[2] - $pb[2]) ** 2;

        return [$best + $length * $length * 0.05, $at];
    }

    /**
     * Unit normal and area of a triangle.
     *
     * @param array<int, float> $a
     * @param array<int, float> $b
     * @param array<int, float> $c
     * @return array{float, float, float, float}
     */
    private static function plane(array $a, array $b, array $c): array
    {
        $ux = $b[0] - $a[0];
        $uy = $b[1] - $a[1];
        $uz = $b[2] - $a[2];
        $wx = $c[0] - $a[0];
        $wy = $c[1] - $a[1];
        $wz = $c[2] - $a[2];
        $x = $uy * $wz - $uz * $wy;
        $y = $uz * $wx - $ux * $wz;
        $z = $ux * $wy - $uy * $wx;
        $len = sqrt($x * $x + $y * $y + $z * $z);

        return $len > 1e-18 ? [$x / $len, $y / $len, $z / $len, $len / 2.0] : [0.0, 0.0, 0.0, 0.0];
    }

    /**
     * @param array<int, array<int, true>> $around
     * @param array<int, array<int, int>> $faces
     * @return array<int, true>
     */
    private static function neighbours(int $vertex, array $around, array $faces): array
    {
        $out = [];
        foreach ($around[$vertex] as $f => $_) {
            foreach ($faces[$f] as $v) {
                if ($v !== $vertex) {
                    $out[$v] = true;
                }
            }
        }

        return $out;
    }
}
