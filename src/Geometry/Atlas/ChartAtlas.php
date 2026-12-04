<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Atlas;

use InvalidArgumentException;
use RuntimeException;

/**
 * UVs for a triangle mesh that has none, all on one page at a requested texel density.
 *
 * Connected triangles facing the same world axis form a chart, projected flat along that axis.
 * Charts whose rectangle stays mostly empty are cut, each is turned into a snug rectangle, and
 * they are packed by their outlines ({@see SkylinePacker}), not by their rectangles.
 *
 * Charts follow shared vertex indices: a mesh whose triangles share none gets one chart per
 * triangle, so weld such a mesh first.
 *
 * Pure and without shared state: plain arrays in, a value object out; safe on worker threads.
 * The same input gives the same atlas.
 *
 * @phpstan-import-type Profile from SkylinePacker
 *
 * @phpstan-type Chart array{facing: int, faces: list<int>, uv: array<int, array{0: float, 1: float}>, w: float, h: float, area: float}
 */
final class ChartAtlas
{
    /** Rectangles shorter than this many texels are never cut for being empty. */
    private const SPLIT_FROM = 32.0;

    /**
     * @param array<int, float|int> $positions x, y, z per vertex
     * @param array<int, int> $indices three vertex indices per triangle
     * @param float $density texels per unit of length, measured in each chart's projection plane
     * @throws InvalidArgumentException for input that is no triangle mesh
     * @throws RuntimeException when the charts do not fit the largest page at any density
     */
    public static function build(array $positions, array $indices, float $density, ?ChartAtlasOptions $options = null): ChartAtlasResult
    {
        $options ??= new ChartAtlasOptions();
        $positions = array_values($positions);
        $indices = array_values($indices);
        self::validate($positions, $indices, $density);
        $faces = intdiv(count($indices), 3);

        [$normals, $areas] = self::faceNormals($positions, $indices);
        $neighbours = self::neighbours($indices, intdiv(count($positions), 3));
        $segments = self::segment($normals, $neighbours, $faces, $options->joinThreshold);
        // Charts are formed for the density the page can hold at best: asked far too much, they
        // would otherwise be cut and kept apart for a size they will never have.
        $likely = min($density, self::densityBound($normals, $areas, $segments, $options->maxSize));
        if ($options->crumbSize > 0.0) {
            $segments = self::mergeCrumbs($positions, $indices, $normals, $areas, $neighbours, $segments, $options->crumbSize / $likely);
        }
        $charts = [];
        foreach ($segments as [$facing, $members]) {
            foreach (self::shape($positions, $indices, $areas, $neighbours, $facing, $members, $likely, $options) as $chart) {
                $charts[] = $chart;
            }
        }
        unset($normals);

        $cell = 2 * $options->padding + 1;
        if (count($charts) * $cell * $cell > $options->maxSize * $options->maxSize) {
            throw new RuntimeException(sprintf('ChartAtlas: %d charts do not fit a page of %d texels.', count($charts), $options->maxSize));
        }

        [$used, $layout] = self::fit($indices, $charts, $density, $options);
        [$width, $height] = [$layout['width'], $layout['height']];

        $remap = $uvs = $axes = [];
        $faceAxis = $faceChart = $faces > 0 ? array_fill(0, $faces, 0) : [];
        $out = $faces > 0 ? array_fill(0, $faces * 3, 0) : [];
        $total = 0.0;
        foreach ($charts as $id => $chart) {
            [$variant, $x, $y, $cellsU, $cellsV] = $layout['places'][$id];
            $total += $chart['area'];
            $atlasVertex = [];
            foreach ($chart['uv'] as $v => [$u, $w]) {
                $u *= $used;
                $w *= $used;
                if (($variant & 1) === 1) {
                    [$u, $w] = [$chart['h'] * $used - $w, $u];
                }
                if ($variant >= 2) {
                    // Half a turn on the same texel grid.
                    [$u, $w] = [$cellsU - 1 - $u, $cellsV - 1 - $w];
                }
                $atlasVertex[$v] = count($remap);
                $remap[] = $v;
                $axes[] = $chart['facing'];
                $uvs[] = max(0.0, min(1.0, ($x + $options->padding + 0.5 + $u) / $width));
                $uvs[] = max(0.0, min(1.0, ($y + $options->padding + 0.5 + $w) / $height));
            }
            foreach ($chart['faces'] as $f) {
                $faceAxis[$f] = $chart['facing'];
                $faceChart[$f] = $id;
                $out[$f * 3] = $atlasVertex[$indices[$f * 3]];
                $out[$f * 3 + 1] = $atlasVertex[$indices[$f * 3 + 1]];
                $out[$f * 3 + 2] = $atlasVertex[$indices[$f * 3 + 2]];
            }
        }

        return new ChartAtlasResult(
            $width,
            $height,
            $used,
            $density,
            $remap,
            $uvs,
            array_values($out),
            $axes,
            array_values($faceAxis),
            array_values($faceChart),
            count($charts),
            $total * $used * $used / ($width * $height),
        );
    }

    /**
     * The position components that become u and v, before any turn, for a projection along $axis
     * (0 = x, 1 = y, 2 = z).
     *
     * @return array{0: int, 1: int}
     */
    public static function plane(int $axis): array
    {
        return match ($axis) {
            0 => [2, 1],
            1 => [0, 2],
            default => [0, 1],
        };
    }

    /**
     * @param list<float|int> $positions
     * @param list<int> $indices
     */
    private static function validate(array $positions, array $indices, float $density): void
    {
        if (count($positions) % 3 !== 0 || count($indices) % 3 !== 0) {
            throw new InvalidArgumentException('ChartAtlas needs three coordinates per vertex and three indices per triangle.');
        }
        if (!is_finite($density) || $density <= 0.0) {
            throw new InvalidArgumentException("ChartAtlas needs a positive finite density, got $density.");
        }
        $vertices = intdiv(count($positions), 3);
        if ($indices !== [] && (min($indices) < 0 || max($indices) >= $vertices)) {
            throw new InvalidArgumentException("ChartAtlas: an index points outside the $vertices vertices.");
        }
        foreach ($positions as $value) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('ChartAtlas: a position is not a finite number.');
            }
        }
    }

    /**
     * @param list<float|int> $positions
     * @param list<int> $indices
     * @return array{0: list<float>, 1: list<float>} unit normal (three values) and area per face
     */
    private static function faceNormals(array $positions, array $indices): array
    {
        $normals = $areas = [];
        for ($i = 0, $n = count($indices); $i < $n; $i += 3) {
            $a = $indices[$i] * 3;
            $b = $indices[$i + 1] * 3;
            $c = $indices[$i + 2] * 3;
            $ux = $positions[$b] - $positions[$a];
            $uy = $positions[$b + 1] - $positions[$a + 1];
            $uz = $positions[$b + 2] - $positions[$a + 2];
            $vx = $positions[$c] - $positions[$a];
            $vy = $positions[$c + 1] - $positions[$a + 1];
            $vz = $positions[$c + 2] - $positions[$a + 2];
            $x = $uy * $vz - $uz * $vy;
            $y = $uz * $vx - $ux * $vz;
            $z = $ux * $vy - $uy * $vx;
            $length = sqrt($x * $x + $y * $y + $z * $z);
            $scale = $length > 0.0 ? 1.0 / $length : 0.0;
            $normals[] = $x * $scale;
            $normals[] = $y * $scale;
            $normals[] = $z * $scale;
            $areas[] = $length * 0.5;
        }

        return [$normals, $areas];
    }

    /**
     * Faces across the edges of every face, as linked lists over the corners: three slots per
     * face, no nested array per edge.
     *
     * @param list<int> $indices
     * @return array{head: array<int, int>, next: list<int>, key: list<int>}
     */
    private static function neighbours(array $indices, int $vertices): array
    {
        $head = $next = $key = [];
        $stride = $vertices + 1;
        for ($i = 0, $n = count($indices); $i < $n; $i++) {
            $p = $indices[$i];
            $q = $indices[$i % 3 === 2 ? $i - 2 : $i + 1];
            $edge = $p < $q ? $p * $stride + $q : $q * $stride + $p;
            $key[] = $edge;
            $next[] = $head[$edge] ?? -1;
            $head[$edge] = $i;
        }

        return ['head' => $head, 'next' => $next, 'key' => $key];
    }

    /**
     * Grows a chart from every face not yet taken: neighbours join while they face the axis the
     * first face faces most.
     *
     * @param list<float> $normals
     * @param array{head: array<int, int>, next: list<int>, key: list<int>} $neighbours
     * @return list<array{0: int, 1: list<int>}> facing and faces
     */
    private static function segment(array $normals, array $neighbours, int $faces, float $join): array
    {
        $charts = [];
        $taken = [];
        for ($seed = 0; $seed < $faces; $seed++) {
            if (isset($taken[$seed])) {
                continue;
            }
            $x = abs($normals[$seed * 3]);
            $y = abs($normals[$seed * 3 + 1]);
            $z = abs($normals[$seed * 3 + 2]);
            $axis = $x >= $y && $x >= $z ? 0 : ($y >= $z ? 1 : 2);
            $sign = $normals[$seed * 3 + $axis] >= 0.0 ? 1.0 : -1.0;
            $members = [$seed];
            $taken[$seed] = true;
            for ($head = 0; $head < count($members); $head++) {
                $corner = $members[$head] * 3;
                for ($k = 0; $k < 3; $k++) {
                    for ($other = $neighbours['head'][$neighbours['key'][$corner + $k]]; $other >= 0; $other = $neighbours['next'][$other]) {
                        $g = intdiv($other, 3);
                        if (!isset($taken[$g]) && $normals[$g * 3 + $axis] * $sign > $join) {
                            $taken[$g] = true;
                            $members[] = $g;
                        }
                    }
                }
            }
            $charts[] = [$axis * 2 + ($sign > 0.0 ? 0 : 1), $members];
        }

        return $charts;
    }

    /**
     * The density at which the projected triangles alone would fill the largest page.
     *
     * @param list<float> $normals
     * @param list<float> $areas
     * @param list<array{0: int, 1: list<int>}> $segments
     */
    private static function densityBound(array $normals, array $areas, array $segments, int $maxSize): float
    {
        $total = 0.0;
        foreach ($segments as [$facing, $members]) {
            $axis = intdiv($facing, 2);
            foreach ($members as $f) {
                $total += $areas[$f] * abs($normals[$f * 3 + $axis]);
            }
        }

        return $total > 0.0 ? $maxSize / sqrt($total) : INF;
    }

    /**
     * Folds charts smaller than $smallest both ways into a neighbouring chart that is not: the
     * one whose axis they face best. Runs until nothing moves, so a patch of crumbs is taken up
     * from its rim inwards. Crumbs without such a neighbour stay.
     *
     * @param list<float|int> $positions
     * @param list<int> $indices
     * @param list<float> $normals
     * @param list<float> $areas
     * @param array{head: array<int, int>, next: list<int>, key: list<int>} $neighbours
     * @param list<array{0: int, 1: list<int>}> $segments
     * @return list<array{0: int, 1: list<int>}>
     */
    private static function mergeCrumbs(array $positions, array $indices, array $normals, array $areas, array $neighbours, array $segments, float $smallest): array
    {
        $owner = $crumbs = [];
        foreach ($segments as $id => [$facing, $members]) {
            [$iu, $iv] = self::plane(intdiv($facing, 2));
            $left = $top = INF;
            $right = $bottom = -INF;
            $small = true;
            foreach ($members as $f) {
                $owner[$f] = $id;
                if (!$small) {
                    continue;
                }
                for ($k = $f * 3, $end = $k + 3; $k < $end; $k++) {
                    $u = $positions[$indices[$k] * 3 + $iu];
                    $v = $positions[$indices[$k] * 3 + $iv];
                    $left = $u < $left ? $u : $left;
                    $right = $u > $right ? $u : $right;
                    $top = $v < $top ? $v : $top;
                    $bottom = $v > $bottom ? $v : $bottom;
                }
                $small = $right - $left < $smallest && $bottom - $top < $smallest;
            }
            if ($small) {
                $crumbs[$id] = true;
            }
        }

        $joined = $added = [];
        do {
            $moved = false;
            foreach (array_keys($crumbs) as $id) {
                if (isset($joined[$id])) {
                    continue;
                }
                $hosts = [];
                foreach ($segments[$id][1] as $f) {
                    for ($k = $f * 3, $end = $k + 3; $k < $end; $k++) {
                        for ($other = $neighbours['head'][$neighbours['key'][$k]]; $other >= 0; $other = $neighbours['next'][$other]) {
                            $host = $owner[intdiv($other, 3)];
                            if (!isset($crumbs[$host])) {
                                $hosts[$host] = true;
                            }
                        }
                    }
                }
                if ($hosts === []) {
                    continue;
                }
                ksort($hosts);
                $best = -INF;
                $into = array_key_first($hosts);
                foreach (array_keys($hosts) as $host) {
                    $facing = $segments[$host][0];
                    $score = 0.0;
                    foreach ($segments[$id][1] as $f) {
                        $score += $areas[$f] * $normals[$f * 3 + intdiv($facing, 2)];
                    }
                    $score = ($facing & 1) === 1 ? -$score : $score;
                    if ($score > $best) {
                        $best = $score;
                        $into = $host;
                    }
                }
                foreach ($segments[$id][1] as $f) {
                    $owner[$f] = $into;
                    $added[$into][] = $f;
                }
                $joined[$id] = true;
                $moved = true;
            }
        } while ($moved);

        $out = [];
        foreach ($segments as $id => [$facing, $members]) {
            if (!isset($joined[$id])) {
                $out[] = [$facing, isset($added[$id]) ? array_merge($members, $added[$id]) : $members];
            }
        }

        return $out;
    }

    /**
     * Projects a chart, turns it and cuts it while it is larger than the largest page or leaves
     * its rectangle mostly empty.
     *
     * @param list<float|int> $positions
     * @param list<int> $indices
     * @param list<float> $areas
     * @param array{head: array<int, int>, next: list<int>, key: list<int>} $neighbours
     * @param list<int> $members
     * @return list<Chart>
     */
    private static function shape(array $positions, array $indices, array $areas, array $neighbours, int $facing, array $members, float $density, ChartAtlasOptions $options): array
    {
        $axis = intdiv($facing, 2);
        [$iu, $iv] = self::plane($axis);
        $longest = $options->maxSize - 2 * $options->padding - 1;
        $done = [];
        $open = [$members];
        while ($open !== []) {
            $faces = array_pop($open);
            $uv = [];
            $area = 0.0;
            foreach ($faces as $f) {
                for ($k = $f * 3, $end = $k + 3; $k < $end; $k++) {
                    $v = $indices[$k];
                    $uv[$v] ??= [(float) $positions[$v * 3 + $iu], (float) $positions[$v * 3 + $iv]];
                }
                // The area in the projection plane: the face's area times its facing.
                $a = $indices[$f * 3];
                $b = $indices[$f * 3 + 1];
                $c = $indices[$f * 3 + 2];
                $area += 0.5 * abs(($uv[$b][0] - $uv[$a][0]) * ($uv[$c][1] - $uv[$a][1]) - ($uv[$c][0] - $uv[$a][0]) * ($uv[$b][1] - $uv[$a][1]));
            }
            [$uv, $w, $h] = self::turn($uv, $options->rotation);

            $wt = $w * $density;
            $ht = $h * $density;
            $oversize = $wt > $longest || $ht > $longest;
            $empty = max($wt, $ht) >= self::SPLIT_FROM
                && $area * $density * $density < $options->minFill * ($wt + 1.0) * ($ht + 1.0);
            if (($oversize || $empty) && count($faces) > 1) {
                $parts = self::cut($indices, $areas, $neighbours, $faces, $uv, $wt >= $ht ? 0 : 1, $oversize);
                if (count($parts) > 1) {
                    // Last in, first out: pushed backwards, the parts are finished in order.
                    for ($i = count($parts) - 1; $i >= 0; $i--) {
                        $open[] = $parts[$i];
                    }
                    continue;
                }
            }
            $done[] = ['facing' => $facing, 'faces' => $faces, 'uv' => $uv, 'w' => $w, 'h' => $h, 'area' => $area];
        }

        return $done;
    }

    /**
     * Moves a chart to the origin and, for free rotation, turns it into the smallest rectangle,
     * lying on its long side.
     *
     * @param array<int, array{0: float, 1: float}> $uv
     * @return array{0: array<int, array{0: float, 1: float}>, 1: float, 2: float} coordinates, width, height
     */
    private static function turn(array $uv, ChartRotation $rotation): array
    {
        $box = self::box($uv, 1.0, 0.0);
        $cos = 1.0;
        $sin = 0.0;
        if ($rotation === ChartRotation::Free && count($uv) > 2) {
            // A flat rectangle repeats every quarter turn: coarse angles first, then ever closer.
            $smallest = ($box[2] - $box[0]) * ($box[3] - $box[1]) * 0.98;
            $angle = 0.0;
            $centre = 0.0;
            foreach ([[15.0, 3], [7.5, 1], [3.75, 1], [1.875, 1]] as [$step, $reach]) {
                for ($i = -$reach; $i <= $reach; $i++) {
                    if ($i === 0) {
                        continue;
                    }
                    $try = $centre + $i * $step;
                    $b = self::box($uv, cos(deg2rad($try)), sin(deg2rad($try)));
                    $size = ($b[2] - $b[0]) * ($b[3] - $b[1]);
                    if ($size < $smallest) {
                        $smallest = $size;
                        $angle = $try;
                        $box = $b;
                    }
                }
                $centre = $angle;
            }
            if ($angle !== 0.0) {
                $cos = cos(deg2rad($angle));
                $sin = sin(deg2rad($angle));
            }
        }
        [$left, $top, $right, $bottom] = $box;
        $w = $right - $left;
        $h = $bottom - $top;
        $upright = $rotation === ChartRotation::Free && $h > $w;
        $out = [];
        foreach ($uv as $v => [$u, $t]) {
            $x = $u * $cos - $t * $sin - $left;
            $y = $u * $sin + $t * $cos - $top;
            $out[$v] = $upright ? [$h - $y, $x] : [$x, $y];
        }

        return $upright ? [$out, $h, $w] : [$out, $w, $h];
    }

    /**
     * @param array<int, array{0: float, 1: float}> $uv
     * @return array{0: float, 1: float, 2: float, 3: float} left, top, right, bottom after the turn
     */
    private static function box(array $uv, float $cos, float $sin): array
    {
        $left = $top = INF;
        $right = $bottom = -INF;
        foreach ($uv as [$u, $t]) {
            $x = $u * $cos - $t * $sin;
            $y = $u * $sin + $t * $cos;
            $left = $x < $left ? $x : $left;
            $right = $x > $right ? $x : $right;
            $top = $y < $top ? $y : $top;
            $bottom = $y > $bottom ? $y : $bottom;
        }

        return [$left, $top, $right, $bottom];
    }

    /**
     * Cuts a chart across the middle of its longer edge into connected parts. Crumbs the cut
     * leaves behind go back to the other side.
     *
     * @param list<int> $indices
     * @param list<float> $areas
     * @param array{head: array<int, int>, next: list<int>, key: list<int>} $neighbours
     * @param list<int> $faces
     * @param array<int, array{0: float, 1: float}> $uv
     * @return list<list<int>>
     */
    private static function cut(array $indices, array $areas, array $neighbours, array $faces, array $uv, int $along, bool $forced): array
    {
        $at = [];
        $low = INF;
        $high = -INF;
        foreach ($faces as $f) {
            $c = ($uv[$indices[$f * 3]][$along] + $uv[$indices[$f * 3 + 1]][$along] + $uv[$indices[$f * 3 + 2]][$along]) / 3.0;
            $at[$f] = $c;
            $low = min($low, $c);
            $high = max($high, $c);
        }
        $middle = ($low + $high) * 0.5;
        $side = [];
        foreach ($at as $f => $c) {
            $side[$f] = $c > $middle ? 1 : 0;
        }
        $parts = self::components($neighbours, $faces, $side);
        if (count($parts) > 2) {
            $total = 0.0;
            foreach ($faces as $f) {
                $total += $areas[$f];
            }
            $flipped = $side;
            foreach ($parts as $part) {
                $area = 0.0;
                foreach ($part as $f) {
                    $area += $areas[$f];
                }
                if ($area < $total * 0.02) {
                    foreach ($part as $f) {
                        $flipped[$f] = 1 - $side[$f];
                    }
                }
            }
            $merged = self::components($neighbours, $faces, $flipped);
            if (count($merged) > 1) {
                $parts = $merged;
            }
        }
        if (count($parts) < 2 && $forced) {
            // All centres on one side, as with a few long triangles: halve the list along the edge.
            asort($at);
            $order = array_keys($at);
            $half = intdiv(count($order), 2);
            foreach ($order as $i => $f) {
                $side[$f] = $i < $half ? 0 : 1;
            }
            $parts = self::components($neighbours, $faces, $side);
        }

        return $parts;
    }

    /**
     * @param array{head: array<int, int>, next: list<int>, key: list<int>} $neighbours
     * @param list<int> $faces
     * @param array<int, int> $side
     * @return list<list<int>> the faces grouped into edge-connected parts of one side each
     */
    private static function components(array $neighbours, array $faces, array $side): array
    {
        $taken = [];
        $parts = [];
        foreach ($faces as $seed) {
            if (isset($taken[$seed])) {
                continue;
            }
            $taken[$seed] = true;
            $part = [$seed];
            for ($head = 0; $head < count($part); $head++) {
                $f = $part[$head];
                for ($k = $f * 3, $end = $k + 3; $k < $end; $k++) {
                    for ($other = $neighbours['head'][$neighbours['key'][$k]]; $other >= 0; $other = $neighbours['next'][$other]) {
                        $g = intdiv($other, 3);
                        if (!isset($taken[$g]) && isset($side[$g]) && $side[$g] === $side[$seed]) {
                            $taken[$g] = true;
                            $part[] = $g;
                        }
                    }
                }
            }
            $parts[] = $part;
        }

        return $parts;
    }

    /**
     * Packs the charts at the requested density; only where the largest page cannot hold them the
     * density comes down, as little as it has to.
     *
     * @param list<int> $indices
     * @param list<Chart> $charts
     * @return array{0: float, 1: array{width: int, height: int, places: array<int, array{0: int, 1: int, 2: int, 3: int, 4: int}>}}
     */
    private static function fit(array $indices, array $charts, float $density, ChartAtlasOptions $options): array
    {
        $tried = $density;
        $tooDense = null;
        for ($attempt = 0; $attempt < 60; $attempt++) {
            [$layout, $shortfall] = self::layout($indices, $charts, $tried, $options);
            if ($layout !== null) {
                break;
            }
            $tooDense = $tried;
            $tried *= min(0.97, $shortfall);
        }
        if (!isset($layout)) {
            throw new RuntimeException(sprintf('ChartAtlas: %d charts do not fit a page of %d texels.', count($charts), $options->maxSize));
        }
        // Close in on the largest density that still fits.
        while ($tooDense !== null && $tooDense > $tried * 1.015) {
            $between = sqrt($tried * $tooDense);
            [$closer] = self::layout($indices, $charts, $between, $options);
            if ($closer === null) {
                $tooDense = $between;
            } else {
                $tried = $between;
                $layout = $closer;
            }
        }

        return [$tried, $layout];
    }

    /**
     * @param list<int> $indices
     * @param list<Chart> $charts
     * @return array{0: array{width: int, height: int, places: array<int, array{0: int, 1: int, 2: int, 3: int, 4: int}>}|null, 1: float}
     *         the layout, or null with a guess at the factor the density has to shrink by
     */
    private static function layout(array $indices, array $charts, float $density, ChartAtlasOptions $options): array
    {
        $max = $options->maxSize;
        $shapes = $cells = $kinds = $rank = [];
        $area = 0;
        $narrowest = 1;
        $longest = 0.0;
        foreach ($charts as $id => $chart) {
            $longest = max($longest, $chart['w'], $chart['h']);
        }
        if ($longest * $density > $max - 2 * $options->padding - 1) {
            return [null, ($max - 2 * $options->padding - 1) / ($longest * $density)];
        }
        foreach ($charts as $id => $chart) {
            [[$lying, $turned], $columns, $rows] = self::profiles($indices, $chart, $density, $options->padding);
            // Orientations 0 to 3: none, a quarter, a half and three quarters of a turn.
            $variants = $options->rotation === ChartRotation::None
                ? [$lying]
                : [$lying, $turned, self::halfTurn($lying), self::halfTurn($turned)];
            $grid = [[$columns, $rows], [$rows, $columns], [$columns, $rows], [$rows, $columns]];
            // Small charts often look the same from several sides: try each outline once.
            $distinct = [0 => $lying];
            foreach (array_slice($variants, 1, null, true) as $k => $variant) {
                foreach ($distinct as $earlier) {
                    if ($earlier['lo'] === $variant['lo'] && $earlier['hi'] === $variant['hi']) {
                        continue 2;
                    }
                }
                $distinct[$k] = $variant;
            }
            $kinds[$id] = array_keys($distinct);
            $shapes[$id] = array_values($distinct);
            $cells[$id] = $grid;
            $first = $shapes[$id][0];
            foreach ($first['lo'] as $i => $lo) {
                $area += $first['hi'][$i] - $lo;
            }
            $narrow = min($first['w'], $options->rotation === ChartRotation::None ? $first['w'] : $first['h']);
            $narrowest = max($narrowest, $narrow);
            // Tall shapes first, as they will lie: the lower of the two edges.
            $rank[$id] = $options->rotation === ChartRotation::None ? $first['h'] : min($first['w'], $first['h']);
        }
        $order = array_keys($charts);
        usort($order, static fn(int $a, int $b): int => $rank[$b] <=> $rank[$a]
            ?: $shapes[$b][0]['w'] * $shapes[$b][0]['h'] <=> $shapes[$a][0]['w'] * $shapes[$a][0]['h']
            ?: $a <=> $b);
        $sorted = [];
        foreach ($order as $id) {
            $sorted[] = $shapes[$id];
        }

        $page = $area <= $max * $max
            ? SkylinePacker::smallestPage($sorted, $area, $narrowest, $max, $options->minSize, $options->shape, $options->alignment)
            : null;
        if ($page === null) {
            return [null, sqrt($max * $max * 0.8 / max(1, $area))];
        }
        $places = [];
        foreach ($order as $i => $id) {
            [$kind, $x, $y] = $page['places'][$i];
            $variant = $kinds[$id][$kind];
            $places[$id] = [$variant, $x, $y, $cells[$id][$variant][0], $cells[$id][$variant][1]];
        }

        return [['width' => $page['width'], 'height' => $page['height'], 'places' => $places], 1.0];
    }

    /**
     * The texels a chart takes with its padding, as columns: [lo, hi) per column, counted from
     * the corner of the chart's own grid; once as the chart lies and once turned a quarter. A
     * column holds everything within the padding of a triangle (in the maximum norm), so shapes
     * that share no texel are at least twice the padding apart.
     *
     * @param list<int> $indices
     * @param Chart $chart
     * @return array{0: array{0: Profile, 1: Profile}, 1: int, 2: int} both profiles, and the columns and rows
     *                                                                of the lying chart without padding
     */
    private static function profiles(array $indices, array $chart, float $density, int $padding): array
    {
        $px = $py = [];
        foreach ($chart['uv'] as $v => [$u, $t]) {
            $px[$v] = $u * $density + 0.5;
            $py[$v] = $t * $density + 0.5;
        }
        $columns = max(1, (int) ceil($chart['w'] * $density + 0.5));
        $rows = max(1, (int) ceil($chart['h'] * $density + 0.5));
        // Turned a quarter, a point (x, y) lies at (turn - y, x).
        $turn = $chart['h'] * $density + 1.0;
        $low = array_fill(0, $columns, INF);
        $high = array_fill(0, $columns, -INF);
        $turnedLow = array_fill(0, $rows, INF);
        $turnedHigh = array_fill(0, $rows, -INF);
        foreach ($chart['faces'] as $f) {
            $a = $indices[$f * 3];
            $b = $indices[$f * 3 + 1];
            $c = $indices[$f * 3 + 2];
            $ax = $px[$a];
            $bx = $px[$b];
            $cx = $px[$c];
            $ay = $py[$a];
            $by = $py[$b];
            $cy = $py[$c];
            $left = $ax < $bx ? ($ax < $cx ? $ax : $cx) : ($bx < $cx ? $bx : $cx);
            $right = $ax > $bx ? ($ax > $cx ? $ax : $cx) : ($bx > $cx ? $bx : $cx);
            $top = $ay < $by ? ($ay < $cy ? $ay : $cy) : ($by < $cy ? $by : $cy);
            $bottom = $ay > $by ? ($ay > $cy ? $ay : $cy) : ($by > $cy ? $by : $cy);

            // A triangle across few columns bounds them as a whole; the loss is a texel or two.
            $from = (int) $left;
            $from = $from < $columns ? $from : $columns - 1;
            $to = (int) $right;
            $to = $to < $columns ? $to : $columns - 1;
            if ($to - $from < 3) {
                do {
                    if ($top < $low[$from]) {
                        $low[$from] = $top;
                    }
                    if ($bottom > $high[$from]) {
                        $high[$from] = $bottom;
                    }
                } while (++$from <= $to);
            } else {
                self::bound($low, $high, $ax, $ay, $bx, $by, $cx, $cy);
            }

            $from = (int) ($turn - $bottom);
            $from = $from < 0 ? 0 : ($from < $rows ? $from : $rows - 1);
            $to = (int) ($turn - $top);
            $to = $to < $rows ? $to : $rows - 1;
            if ($to - $from < 3) {
                do {
                    if ($left < $turnedLow[$from]) {
                        $turnedLow[$from] = $left;
                    }
                    if ($right > $turnedHigh[$from]) {
                        $turnedHigh[$from] = $right;
                    }
                } while (++$from <= $to);
            } else {
                self::bound($turnedLow, $turnedHigh, $turn - $ay, $ax, $turn - $by, $bx, $turn - $cy, $cx);
            }
        }

        return [[self::pad($low, $high, $padding), self::pad($turnedLow, $turnedHigh, $padding)], $columns, $rows];
    }

    /**
     * Bounds the columns a wide triangle crosses: inside a column it reaches as far as the parts
     * of its edges there do.
     *
     * @param array<int, float> $low
     * @param array<int, float> $high
     */
    private static function bound(array &$low, array &$high, float $ax, float $ay, float $bx, float $by, float $cx, float $cy): void
    {
        $last = count($low) - 1;
        foreach ([[$ax, $ay, $bx, $by], [$bx, $by, $cx, $cy], [$cx, $cy, $ax, $ay]] as [$px, $py, $qx, $qy]) {
            if ($px > $qx) {
                [$px, $py, $qx, $qy] = [$qx, $qy, $px, $py];
            }
            $slope = $qx > $px ? ($qy - $py) / ($qx - $px) : 0.0;
            for ($i = max(0, (int) $px), $end = min($last, (int) $qx); $i <= $end; $i++) {
                if ($qx > $px) {
                    $one = $py + (($px > $i ? $px : $i) - $px) * $slope;
                    $two = $py + (($qx < $i + 1 || $i === $last ? $qx : $i + 1) - $px) * $slope;
                } else {
                    $one = $py;
                    $two = $qy;
                }
                $low[$i] = min($low[$i], $one, $two);
                $high[$i] = max($high[$i], $one, $two);
            }
        }
    }

    /**
     * Widens column bounds by the padding on all sides and rounds them out to whole texels.
     *
     * @param array<int, float> $low
     * @param array<int, float> $high
     * @return Profile
     */
    private static function pad(array $low, array $high, int $padding): array
    {
        $last = count($low) - 1;
        $reach = 2 * $padding;
        $lo = $hi = [];
        $sum = 0;
        $tall = 0;
        for ($i = 0, $w = $last + 1 + $reach; $i < $w; $i++) {
            $min = INF;
            $max = -INF;
            for ($j = $i > $reach ? $i - $reach : 0, $end = $i < $last ? $i : $last; $j <= $end; $j++) {
                $min = $low[$j] < $min ? $low[$j] : $min;
                $max = $high[$j] > $max ? $high[$j] : $max;
            }
            // A column no triangle reaches (only past the end of a degenerate chart) takes one row.
            $bottom = $min === INF ? 0 : max(0, (int) floor($min));
            $top = $max === -INF ? 1 : (int) ceil($max + $reach);
            $lo[] = $bottom;
            $hi[] = $top;
            $sum += $bottom;
            $tall = $top > $tall ? $top : $tall;
        }

        return ['w' => count($lo), 'h' => $tall, 'lo' => $lo, 'hi' => $hi, 'sum' => $sum];
    }
    /**
     * @param Profile $shape
     * @return Profile
     */
    private static function halfTurn(array $shape): array
    {
        $h = $shape['h'];
        $lo = $hi = [];
        $sum = 0;
        for ($i = $shape['w'] - 1; $i >= 0; $i--) {
            $lo[] = $bottom = $h - $shape['hi'][$i];
            $hi[] = $h - $shape['lo'][$i];
            $sum += $bottom;
        }

        return ['w' => $shape['w'], 'h' => $h, 'lo' => $lo, 'hi' => $hi, 'sum' => $sum];
    }
}
