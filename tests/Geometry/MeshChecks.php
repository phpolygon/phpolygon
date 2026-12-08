<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use PHPolygon\Geometry\MeshData;

/** Shared checks for generated surfaces. */
final class MeshChecks
{
    /** Directed edges (by position) without their opposite: 0 for a closed surface. */
    public static function unmatchedEdges(MeshData $mesh): int
    {
        $key = static fn (int $i): string => sprintf(
            '%.6f,%.6f,%.6f',
            round($mesh->vertices[$i * 3], 6) + 0.0,
            round($mesh->vertices[$i * 3 + 1], 6) + 0.0,
            round($mesh->vertices[$i * 3 + 2], 6) + 0.0,
        );
        $edges = [];
        foreach (array_chunk($mesh->indices, 3) as [$a, $b, $c]) {
            foreach ([[$a, $b], [$b, $c], [$c, $a]] as [$u, $v]) {
                $from = $key($u);
                $to = $key($v);
                if ($from === $to) {
                    continue;
                }
                $forward = $from . '|' . $to;
                $backward = $to . '|' . $from;
                if (($edges[$backward] ?? 0) > 0) {
                    $edges[$backward]--;
                } else {
                    $edges[$forward] = ($edges[$forward] ?? 0) + 1;
                }
            }
        }

        return (int) array_sum($edges);
    }

    /** Negative for the winding of LatheMesh. */
    public static function signedVolume(MeshData $mesh): float
    {
        $v = $mesh->vertices;
        $sum = 0.0;
        foreach (array_chunk($mesh->indices, 3) as [$a, $b, $c]) {
            [$a, $b, $c] = [$a * 3, $b * 3, $c * 3];
            $sum += $v[$a] * ($v[$b + 1] * $v[$c + 2] - $v[$b + 2] * $v[$c + 1])
                + $v[$a + 1] * ($v[$b + 2] * $v[$c] - $v[$b] * $v[$c + 2])
                + $v[$a + 2] * ($v[$b] * $v[$c + 1] - $v[$b + 1] * $v[$c]);
        }

        return $sum / 6.0;
    }

    public static function isFiniteWithUnitNormals(MeshData $mesh): bool
    {
        foreach ($mesh->vertices as $value) {
            if (!is_finite($value)) {
                return false;
            }
        }
        foreach (array_chunk($mesh->normals, 3) as [$x, $y, $z]) {
            if (abs(sqrt($x * $x + $y * $y + $z * $z) - 1.0) > 1e-3) {
                return false;
            }
        }

        return true;
    }

    /** @return array{list<float>, list<float>} minimum and maximum corner */
    public static function bounds(MeshData $mesh): array
    {
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];
        foreach ($mesh->vertices as $i => $value) {
            $axis = $i % 3;
            $min[$axis] = min($min[$axis], $value);
            $max[$axis] = max($max[$axis], $value);
        }

        return [array_values($min), array_values($max)];
    }
}
