<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Atlas;

/**
 * Places shapes given as column profiles on a page of fixed width: every column of a shape
 * occupies the texels [lo, hi), every column of the page is filled up to its skyline. A shape
 * comes down until one of its columns touches the skyline, so a hollow underside sits over a
 * bulge below it instead of over the whole rectangle around it. Pure.
 *
 * @internal used by {@see ChartAtlas} and {@see AtlasPagePacker}
 *
 * @phpstan-type Profile array{w: int, h: int, lo: list<int>, hi: list<int>, sum: int}
 */
final class SkylinePacker
{
    /** Shapes up to this wide are only tried over the lowest point of the skyline. */
    private const SMALL = 24;
    /** From this many shapes on, one page width is tried: so many fill any width about alike. */
    private const MANY = 1500;

    /**
     * @param list<non-empty-list<Profile>> $shapes the allowed orientations of every shape, in the order of placing
     * @param bool $skip leave out what does not fit instead of giving up
     * @param bool $everywhere try every column for every shape: affordable for a handful of shapes,
     *                         too slow for the thousands of charts of a mesh
     * @return ($skip is true
     *     ? array{height: int, places: list<array{0: int, 1: int, 2: int}|null>}
     *     : array{height: int, places: list<array{0: int, 1: int, 2: int}>}|null) places: orientation, x, y
     *         per shape (null: left out); null when they do not all fit below $limit
     */
    public static function pack(array $shapes, int $width, int $limit, bool $skip = false, bool $everywhere = false): ?array
    {
        if ($width < 1) {
            throw new \InvalidArgumentException("SkylinePacker: a page needs a width, got $width.");
        }
        $sky = array_fill(0, $width, 0);
        $height = 0;
        $places = [];
        foreach ($shapes as $variants) {
            $best = INF;
            $found = null;
            $low = null;
            foreach ($variants as $k => $shape) {
                $w = $shape['w'];
                $h = $shape['h'];
                $last = $width - $w;
                if ($last < 0 || $h > $limit) {
                    continue;
                }
                $at = -1;
                if ($w <= self::SMALL && !$everywhere) {
                    // A small shape belongs into the deepest hollow: only the columns that reach
                    // over the lowest point of the skyline are tried.
                    $low ??= array_search(min($sky), $sky, true);
                    for ($x = max(0, $low - $w + 1), $end = min($last, $low); $x <= $end; $x++) {
                        $score = self::score($sky, $shape, $x, $limit, $best);
                        if ($score < $best) {
                            $best = $score;
                            $at = $x;
                        }
                    }
                    if ($at >= 0) {
                        $found = [$k, $at];
                    }
                    if ($found !== null) {
                        continue;
                    }
                }
                // Wide shapes are tried at every few columns first, then around the best of those.
                $step = $everywhere ? 1 : max(2, min(12, $w >> 2));
                for ($x = 0;; $x += $step) {
                    $x = $x > $last ? $last : $x;
                    $score = self::score($sky, $shape, $x, $limit, $best);
                    if ($score < $best) {
                        $best = $score;
                        $at = $x;
                    }
                    if ($x === $last) {
                        break;
                    }
                }
                if ($at < 0) {
                    continue;
                }
                for ($x = max(0, $at - $step + 1), $end = min($last, $at + $step - 1); $x <= $end; $x++) {
                    $score = self::score($sky, $shape, $x, $limit, $best);
                    if ($score < $best) {
                        $best = $score;
                        $at = $x;
                    }
                }
                $found = [$k, $at];
            }
            if ($found === null) {
                if (!$skip) {
                    return null;
                }
                $places[] = null;
                continue;
            }
            [$k, $x] = $found;
            $shape = $variants[$k];
            $y = 0;
            foreach ($shape['lo'] as $i => $lo) {
                $t = $sky[$x + $i] - $lo;
                $y = $t > $y ? $t : $y;
            }
            foreach ($shape['hi'] as $i => $hi) {
                $sky[$x + $i] = $y + $hi;
            }
            $height = max($height, $y + $shape['h']);
            $places[] = [$k, $x, $y];
        }

        return ['height' => $height, 'places' => $places];
    }

    /**
     * How good a position is, lower is better: the top the shape reaches, plus the mean depth of
     * the gap it closes off under itself. INF where it exceeds the limit or cannot beat $best.
     *
     * @param array<int, int> $sky
     * @param Profile $shape
     */
    private static function score(array $sky, array $shape, int $x, int $limit, float $best): float
    {
        $h = $shape['h'];
        $most = $limit - $h;
        if ($best - $h < $most) {
            $most = (int) ($best - $h);
        }
        $y = $filled = 0;
        foreach ($shape['lo'] as $i => $lo) {
            $s = $sky[$x + $i];
            $filled += $s;
            if ($s - $lo > $y) {
                $y = $s - $lo;
                if ($y > $most) {
                    return INF;
                }
            }
        }
        $w = $shape['w'];

        return $y + $h + ($y * $w + $shape['sum'] - $filled) / $w;
    }

    /**
     * The smallest allowed page found for the shapes, trying a few likely widths.
     *
     * @param list<non-empty-list<Profile>> $shapes
     * @param int $area texels the shapes take, a lower bound of the page
     * @param int $narrowest columns the widest shape needs
     * @return array{width: int, height: int, places: list<array{0: int, 1: int, 2: int}>}|null null when
     *                                                                         the largest page is too small
     */
    public static function smallestPage(array $shapes, int $area, int $narrowest, int $max, int $min, AtlasPageShape $shape, int $alignment, bool $everywhere = false): ?array
    {
        $least = max($min, $narrowest);
        if ($shape === AtlasPageShape::SquarePowerOfTwo) {
            for ($size = self::power(max($least, (int) ceil(sqrt($area)))); $size <= $max; $size *= 2) {
                $packed = self::pack($shapes, $size, $size, false, $everywhere);
                if ($packed !== null) {
                    return ['width' => $size, 'height' => $size, 'places' => $packed['places']];
                }
            }

            return null;
        }

        $aligned = $shape === AtlasPageShape::Aligned;
        // The width of a roughly square page, three quarters full.
        $guess = max(1.0, sqrt($area / 0.75));
        $widths = [];
        if ($aligned) {
            foreach (count($shapes) > self::MANY ? [1.0] : [1.0, 0.85, 1.2] as $factor) {
                $widths[] = min($max, self::align(max($least, (int) ceil($guess * $factor)), $alignment));
            }
        } else {
            for ($width = self::power($least); $width <= $max; $width *= 2) {
                $widths[] = $width;
            }
            usort($widths, static fn(int $a, int $b): int => abs(log($a / $guess)) <=> abs(log($b / $guess)) ?: $a <=> $b);
        }
        $round = static fn(int $height): int => $aligned
            ? self::align(max($min, $height), $alignment)
            : self::power(max($min, $height));

        $best = null;
        $smallest = PHP_INT_MAX;
        $widths = array_values(array_unique($widths));
        // The widest page is the last resort when none of the likely widths holds the shapes.
        for ($i = 0; $i < count($widths) || ($best === null && !in_array($max, $widths, true)); $i++) {
            $width = $widths[$i] ?? ($widths[] = $max);
            if ($round(intdiv($area + $width - 1, $width)) * $width >= $smallest) {
                continue;
            }
            $packed = self::pack($shapes, $width, $best === null ? $max : min($max, intdiv($smallest - 1, $width)), false, $everywhere);
            if ($packed === null) {
                continue;
            }
            $height = $round($packed['height']);
            if ($height <= $max && $width * $height < $smallest) {
                $smallest = $width * $height;
                $best = ['width' => $width, 'height' => $height, 'places' => $packed['places']];
            }
        }

        return $best;
    }

    private static function power(int $value): int
    {
        $power = 1;
        while ($power < $value) {
            $power <<= 1;
        }

        return $power;
    }

    private static function align(int $value, int $alignment): int
    {
        return intdiv($value + $alignment - 1, $alignment) * $alignment;
    }
}
