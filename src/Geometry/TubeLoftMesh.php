<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

use PHPolygon\Math\Vec3;
use PHPolygon\Runtime\PerfProfiler;

/**
 * Loft a closed, smooth skin through cross-sections along a FREE PATH – the
 * bent counterpart of {@see EllipseLoftMesh}, whose rings can only be stacked
 * along Y. A finger with its knuckles, a tail, a horn, a curved handle: every
 * {@see TubeStation} has its own centre and radii.
 *
 * The rings stand across the path (tangent by central difference). $up fixes
 * their roll: it is projected into each ring's plane, so it must not run
 * parallel to the path anywhere. The side axis is tangent × up.
 *
 * Both ends are closed with rounded caps ($capStart / $capEnd = how far the cap
 * bulges past the end station along the path, 0 = a flat lid). Shading is
 * smooth, the UV seam shares its normal, and the winding matches
 * {@see LatheMesh}, so lathes, lofts and tubes can be merged into one model.
 */
final class TubeLoftMesh
{
    /**
     * @param list<TubeStation> $stations Cross-sections in path order (at least 2).
     */
    public static function generate(
        array $stations,
        Vec3 $up,
        int $segments = 12,
        float $capStart = 0.0,
        float $capEnd = 0.0,
        int $capSteps = 3,
    ): MeshData {
        return PerfProfiler::section('mesh.generate.tube_loft', static fn(): MeshData
            => self::generateImpl($stations, $up, max(3, $segments), max(0.0, $capStart), max(0.0, $capEnd), max(1, $capSteps)));
    }

    /**
     * @param list<TubeStation> $stations
     */
    private static function generateImpl(array $stations, Vec3 $up, int $segments, float $capStart, float $capEnd, int $capSteps): MeshData
    {
        $count = count($stations);
        if ($count < 2) {
            throw new \InvalidArgumentException('TubeLoftMesh: at least two stations are needed');
        }

        // Per station: tangent, ring "up" and side axis.
        $frames = [];
        foreach ($stations as $i => $station) {
            $a = $stations[max(0, $i - 1)]->center;
            $b = $stations[min($count - 1, $i + 1)]->center;
            $t = $b->sub($a);
            if ($t->length() < 1e-9) {
                throw new \InvalidArgumentException("TubeLoftMesh: station {$i} has no direction (coincident neighbours)");
            }
            $t = $t->normalize();
            $n = $up->sub($t->mul($t->dot($up)));
            if ($n->length() < 1e-6) {
                throw new \InvalidArgumentException("TubeLoftMesh: the up vector runs along the path at station {$i}");
            }
            $n = $n->normalize();
            $frames[] = [$t, $n, $t->cross($n)];
        }

        // Rows along the path: start cap (pole first), stations, end cap (pole last).
        $rows = [];
        $first = $stations[0];
        for ($k = $capSteps; $k >= 1; $k--) {
            $a = M_PI_2 * $k / $capSteps;
            $rows[] = [self::capStation($first, cos($a), $frames[0][0]->mul(-$capStart * sin($a))), $frames[0]];
        }
        foreach ($stations as $i => $station) {
            $rows[] = [$station, $frames[$i]];
        }
        $last = $stations[$count - 1];
        for ($k = 1; $k <= $capSteps; $k++) {
            $a = M_PI_2 * $k / $capSteps;
            $rows[] = [self::capStation($last, cos($a), $frames[$count - 1][0]->mul($capEnd * sin($a))), $frames[$count - 1]];
        }

        $rowCount = count($rows);
        $vertices = [];
        $uvs = [];
        for ($j = 0; $j <= $segments; $j++) {
            $phi = 2.0 * M_PI * ($j % $segments) / $segments;
            $s = sin($phi);
            $c = cos($phi);
            foreach ($rows as $i => [$ring, [, $n, $side]]) {
                $sm = ($ring->sidePos + $ring->sideNeg) / 2.0;
                $sd = ($ring->sidePos - $ring->sideNeg) / 2.0;
                $um = ($ring->up + $ring->down) / 2.0;
                $ud = ($ring->up - $ring->down) / 2.0;
                $x = $s * ($sm + $sd * $s);
                $y = $c * ($um + $ud * $c);
                if ($ring->boxiness > 0.0) {
                    // Superellipse: push the outline out toward the corners.
                    $e = 1.0 - min(0.9, $ring->boxiness);
                    $x *= abs($s) < 1e-9 ? 1.0 : abs($s) ** ($e - 1.0);
                    $y *= abs($c) < 1e-9 ? 1.0 : abs($c) ** ($e - 1.0);
                }
                array_push(
                    $vertices,
                    $ring->center->x + $side->x * $x + $n->x * $y,
                    $ring->center->y + $side->y * $x + $n->y * $y,
                    $ring->center->z + $side->z * $x + $n->z * $y,
                );
                array_push($uvs, $j / $segments, $i / ($rowCount - 1));
            }
        }

        // The ring runs from "up" toward the side axis (= tangent × up), i.e.
        // clockwise seen from the path's end; this order keeps LatheMesh's winding.
        $indices = [];
        for ($j = 0; $j < $segments; $j++) {
            for ($i = 0; $i < $rowCount - 1; $i++) {
                $a = $j * $rowCount + $i;
                $b = ($j + 1) * $rowCount + $i;
                $c = ($j + 1) * $rowCount + $i + 1;
                $d = $j * $rowCount + $i + 1;
                array_push($indices, $a, $c, $b, $a, $d, $c);
            }
        }

        return new MeshData($vertices, self::normals($vertices, $indices, $segments, $rowCount), $uvs, $indices);
    }

    private static function capStation(TubeStation $station, float $factor, Vec3 $shift): TubeStation
    {
        return new TubeStation(
            $station->center->add($shift),
            $station->sidePos * $factor,
            $station->sideNeg * $factor,
            $station->up * $factor,
            $station->down * $factor,
            $station->boxiness,
        );
    }

    /**
     * Area-weighted vertex normals; the duplicated seam column and the collapsed
     * pole rings each share one normal.
     *
     * @param list<float> $vertices
     * @param list<int> $indices
     * @return list<float>
     */
    private static function normals(array $vertices, array $indices, int $segments, int $rowCount): array
    {
        $sum = array_fill(0, count($vertices), 0.0);
        for ($t = 0, $n = count($indices); $t < $n; $t += 3) {
            $ia = $indices[$t] * 3;
            $ib = $indices[$t + 1] * 3;
            $ic = $indices[$t + 2] * 3;
            $ux = $vertices[$ib] - $vertices[$ia];
            $uy = $vertices[$ib + 1] - $vertices[$ia + 1];
            $uz = $vertices[$ib + 2] - $vertices[$ia + 2];
            $wx = $vertices[$ic] - $vertices[$ia];
            $wy = $vertices[$ic + 1] - $vertices[$ia + 1];
            $wz = $vertices[$ic + 2] - $vertices[$ia + 2];
            // In LatheMesh winding (b−a)×(c−a) points inward, hence the negation.
            $f = [-($uy * $wz - $uz * $wy), -($uz * $wx - $ux * $wz), -($ux * $wy - $uy * $wx)];
            foreach ([$ia, $ib, $ic] as $o) {
                for ($k = 0; $k < 3; $k++) {
                    $sum[$o + $k] += $f[$k];
                }
            }
        }
        $seam = $segments * $rowCount * 3;
        for ($o = 0; $o < $rowCount * 3; $o++) {
            $total = $sum[$o] + $sum[$seam + $o];
            $sum[$o] = $total;
            $sum[$seam + $o] = $total;
        }
        foreach ([0, $rowCount - 1] as $row) {
            for ($k = 0; $k < 3; $k++) {
                $pole = 0.0;
                for ($j = 0; $j < $segments; $j++) {
                    $pole += $sum[($j * $rowCount + $row) * 3 + $k];
                }
                for ($j = 0; $j <= $segments; $j++) {
                    $sum[($j * $rowCount + $row) * 3 + $k] = $pole;
                }
            }
        }

        $normals = [];
        for ($o = 0, $n = count($sum); $o < $n; $o += 3) {
            $len = sqrt($sum[$o] ** 2 + $sum[$o + 1] ** 2 + $sum[$o + 2] ** 2);
            if ($len > 1e-14) {
                array_push($normals, $sum[$o] / $len, $sum[$o + 1] / $len, $sum[$o + 2] / $len);
            } else {
                array_push($normals, 0.0, 1.0, 0.0);
            }
        }

        return $normals;
    }
}
