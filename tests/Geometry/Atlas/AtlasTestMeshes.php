<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry\Atlas;

/**
 * Welded, UV-less meshes for the atlas tests. The engine primitives split their vertices along
 * the UV seam; an unwrap input has no seams, so these are built closed.
 *
 * @phpstan-type Mesh array{positions: list<float>, indices: list<int>}
 */
final class AtlasTestMeshes
{
    /** @return Mesh */
    public static function torus(float $major, float $minor, int $rings, int $sides): array
    {
        $positions = $indices = [];
        for ($r = 0; $r < $rings; $r++) {
            $a = 2.0 * M_PI * $r / $rings;
            for ($s = 0; $s < $sides; $s++) {
                $b = 2.0 * M_PI * $s / $sides;
                $d = $major + $minor * cos($b);
                array_push($positions, $d * cos($a), $minor * sin($b), $d * sin($a));
            }
        }
        for ($r = 0; $r < $rings; $r++) {
            for ($s = 0; $s < $sides; $s++) {
                $p = $r * $sides + $s;
                $q = (($r + 1) % $rings) * $sides + $s;
                $p1 = $r * $sides + ($s + 1) % $sides;
                $q1 = (($r + 1) % $rings) * $sides + ($s + 1) % $sides;
                array_push($indices, $p, $p1, $q, $q, $p1, $q1);
            }
        }

        return ['positions' => $positions, 'indices' => $indices];
    }

    /**
     * A capsule along the direction ($dx, $dy, $dz): a sphere pulled apart along that axis.
     * A length of 0 gives a sphere.
     *
     * @return Mesh
     */
    public static function capsule(float $radius, float $length, float $dx, float $dy, float $dz, int $stacks, int $slices): array
    {
        $l = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
        [$dx, $dy, $dz] = [$dx / $l, $dy / $l, $dz / $l];
        // Two vectors across the axis.
        [$ax, $ay, $az] = abs($dy) < 0.9 ? [$dz, 0.0, -$dx] : [0.0, -$dz, $dy];
        $l = sqrt($ax * $ax + $ay * $ay + $az * $az);
        [$ax, $ay, $az] = [$ax / $l, $ay / $l, $az / $l];
        [$bx, $by, $bz] = [$ay * $dz - $az * $dy, $az * $dx - $ax * $dz, $ax * $dy - $ay * $dx];

        $positions = $indices = [];
        $rows = [];
        for ($i = 1; $i < $stacks; $i++) {
            $t = M_PI * $i / $stacks;
            $along = -cos($t) * $radius + ($i * 2 < $stacks ? -0.5 : 0.5) * $length;
            $rows[] = [$along, sin($t) * $radius];
        }
        foreach ($rows as [$along, $ring]) {
            for ($s = 0; $s < $slices; $s++) {
                $p = 2.0 * M_PI * $s / $slices;
                $c = cos($p) * $ring;
                $n = sin($p) * $ring;
                array_push($positions, $dx * $along + $ax * $c + $bx * $n, $dy * $along + $ay * $c + $by * $n, $dz * $along + $az * $c + $bz * $n);
            }
        }
        $bottom = intdiv(count($positions), 3);
        $end = $radius + 0.5 * $length;
        array_push($positions, -$dx * $end, -$dy * $end, -$dz * $end, $dx * $end, $dy * $end, $dz * $end);
        $top = $bottom + 1;
        $count = count($rows);
        for ($s = 0; $s < $slices; $s++) {
            $t = ($s + 1) % $slices;
            array_push($indices, $bottom, $s, $t);
            array_push($indices, $top, ($count - 1) * $slices + $t, ($count - 1) * $slices + $s);
            for ($r = 0; $r + 1 < $count; $r++) {
                $p = $r * $slices;
                $q = $p + $slices;
                array_push($indices, $p + $s, $q + $s, $p + $t, $p + $t, $q + $s, $q + $t);
            }
        }

        // The index order above is chosen for one handedness of the frame; make it face outward.
        if (self::volume($positions, $indices) < 0.0) {
            for ($i = 0, $n = count($indices); $i < $n; $i += 3) {
                [$indices[$i + 1], $indices[$i + 2]] = [$indices[$i + 2], $indices[$i + 1]];
            }
        }

        return ['positions' => $positions, 'indices' => array_values($indices)];
    }

    /**
     * A flat ring in the XZ plane: one chart whose box is mostly empty.
     *
     * @return Mesh
     */
    public static function ring(float $outer, float $inner, int $segments): array
    {
        $positions = $indices = [];
        for ($s = 0; $s < $segments; $s++) {
            $a = 2.0 * M_PI * $s / $segments;
            array_push($positions, cos($a) * $outer, 0.0, sin($a) * $outer, cos($a) * $inner, 0.0, sin($a) * $inner);
        }
        for ($s = 0; $s < $segments; $s++) {
            $p = $s * 2;
            $q = (($s + 1) % $segments) * 2;
            array_push($indices, $p, $p + 1, $q, $q, $p + 1, $q + 1);
        }

        return ['positions' => $positions, 'indices' => $indices];
    }

    /**
     * A flat rectangle in the XY plane, as a strip of $segments quads along X.
     *
     * @return Mesh
     */
    public static function strip(float $length, float $height, int $segments): array
    {
        $positions = $indices = [];
        for ($s = 0; $s <= $segments; $s++) {
            $x = $length * $s / $segments;
            array_push($positions, $x, 0.0, 0.0, $x, $height, 0.0);
        }
        for ($s = 0; $s < $segments; $s++) {
            $p = $s * 2;
            array_push($indices, $p, $p + 2, $p + 1, $p + 1, $p + 2, $p + 3);
        }

        return ['positions' => $positions, 'indices' => $indices];
    }

    /**
     * A flat grid with small sharp spikes: the flanks face another way than the grid around them
     * and each is only a few triangles, as noisy iso-surfaces have them by the thousand.
     *
     * @return Mesh
     */
    public static function spiky(): array
    {
        $cells = 60;
        $edge = 0.005;
        $positions = $indices = [];
        for ($z = 0; $z <= $cells; $z++) {
            for ($x = 0; $x <= $cells; $x++) {
                array_push($positions, $x * $edge, $x % 4 === 2 && $z % 4 === 2 ? 0.012 : 0.0, $z * $edge);
            }
        }
        for ($z = 0; $z < $cells; $z++) {
            for ($x = 0; $x < $cells; $x++) {
                $p = $z * ($cells + 1) + $x;
                $q = $p + $cells + 1;
                array_push($indices, $p, $q, $p + 1, $p + 1, $q, $q + 1);
            }
        }

        return ['positions' => $positions, 'indices' => $indices];
    }

    /**
     * Deterministic pile of tori, capsules and spheres of different sizes.
     *
     * @return Mesh
     */
    public static function cluster(): array
    {
        $parts = [self::torus(0.3, 0.07, 48, 20)];
        for ($i = 0; $i < 14; $i++) {
            $parts[] = self::capsule(0.03 + 0.012 * ($i % 5), 0.04 * ($i % 4), sin($i * 1.7), cos($i * 0.9), sin($i * 0.4 + 1.0), 12, 16);
        }

        return self::join($parts);
    }

    /**
     * @param list<Mesh> $parts
     * @return Mesh
     */
    public static function join(array $parts): array
    {
        $positions = $indices = [];
        foreach ($parts as $n => $part) {
            $base = intdiv(count($positions), 3);
            for ($i = 0, $c = count($part['positions']); $i < $c; $i += 3) {
                array_push($positions, $part['positions'][$i] + $n * 0.7, $part['positions'][$i + 1], $part['positions'][$i + 2]);
            }
            foreach ($part['indices'] as $index) {
                $indices[] = $index + $base;
            }
        }

        return ['positions' => $positions, 'indices' => $indices];
    }

    /**
     * @param list<float> $p
     * @param array<int, int> $indices
     */
    private static function volume(array $p, array $indices): float
    {
        $sum = 0.0;
        for ($i = 0, $n = count($indices); $i < $n; $i += 3) {
            [$a, $b, $c] = [$indices[$i] * 3, $indices[$i + 1] * 3, $indices[$i + 2] * 3];
            $sum += $p[$a] * ($p[$b + 1] * $p[$c + 2] - $p[$b + 2] * $p[$c + 1])
                + $p[$a + 1] * ($p[$b + 2] * $p[$c] - $p[$b] * $p[$c + 2])
                + $p[$a + 2] * ($p[$b] * $p[$c + 1] - $p[$b + 1] * $p[$c]);
        }

        return $sum;
    }
}
