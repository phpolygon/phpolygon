<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Atlas;

use InvalidArgumentException;

/**
 * Collects finished textures, such as the atlases of the parts of one model, on shared pages,
 * so that parts with the same material become one mesh and one draw. Textures are not turned.
 * Each keeps whatever padding it carries inside its own rectangle; none is added between them.
 *
 * After packing, a UV of the texture at [x, y] becomes
 * ((x + u * width) / pageWidth, (y + v * height) / pageHeight).
 *
 * Pure and deterministic; safe on worker threads.
 */
final class AtlasPagePacker
{
    /**
     * @param array<array{0: int, 1: int}> $sizes key => width and height in texels
     * @param int $maxSize largest page edge
     * @param AtlasPageShape $shape which page sizes are allowed
     * @param int $alignment textures are placed on multiples of this, and aligned pages have such
     *                       edges: 8 keeps them whole in a half-size map and its 4x4 blocks
     * @return list<array{width: int, height: int, places: array<array{0: int, 1: int}>}>
     *         places: key => top left corner on that page
     * @throws InvalidArgumentException for a texture without area or larger than the largest page
     */
    public static function pack(array $sizes, int $maxSize = 2048, AtlasPageShape $shape = AtlasPageShape::Aligned, int $alignment = 8): array
    {
        if ($alignment < 1 || $maxSize < $alignment || $maxSize % $alignment !== 0) {
            throw new InvalidArgumentException("AtlasPagePacker: maxSize $maxSize must be a multiple of the alignment $alignment.");
        }
        if ($shape !== AtlasPageShape::Aligned && (($maxSize & ($maxSize - 1)) !== 0 || ($alignment & ($alignment - 1)) !== 0)) {
            throw new InvalidArgumentException("AtlasPagePacker: power of two pages need a power of two maxSize and alignment.");
        }
        // Everything is counted in cells of one alignment step.
        $max = intdiv($maxSize, $alignment);
        $cells = [];
        foreach ($sizes as $key => [$width, $height]) {
            if ($width < 1 || $height < 1 || $width > $maxSize || $height > $maxSize) {
                throw new InvalidArgumentException("AtlasPagePacker: a texture of $width x $height does not fit pages of $maxSize.");
            }
            $cells[$key] = [intdiv($width + $alignment - 1, $alignment), intdiv($height + $alignment - 1, $alignment)];
        }
        $left = array_keys($cells);
        $position = array_flip($left);
        usort($left, static fn(int|string $a, int|string $b): int => $cells[$b][1] <=> $cells[$a][1]
            ?: $cells[$b][0] <=> $cells[$a][0]
            ?: $position[$a] <=> $position[$b]);

        $shapes = [];
        foreach ($cells as $key => [$w, $h]) {
            $shapes[$key] = [['w' => $w, 'h' => $h, 'lo' => array_fill(0, $w, 0), 'hi' => array_fill(0, $w, $h), 'sum' => 0]];
        }

        $pages = [];
        while ($left !== []) {
            // What fits one largest page, then the smallest page that holds just that.
            $try = [];
            foreach ($left as $key) {
                $try[] = $shapes[$key];
            }
            $filled = SkylinePacker::pack($try, $max, $max, true, true);
            $taken = $over = [];
            foreach ($left as $i => $key) {
                if ($filled['places'][$i] === null) {
                    $over[] = $key;
                } else {
                    $taken[] = $key;
                }
            }
            if ($taken === []) {
                throw new \LogicException('AtlasPagePacker: an empty page took no texture.');
            }
            [$taken, $page] = self::shrink($taken, $cells, $shapes, $max, $shape);
            $places = [];
            foreach ($taken as $i => $key) {
                $places[$key] = [$page['places'][$i][1] * $alignment, $page['places'][$i][2] * $alignment];
            }
            $pages[] = ['width' => $page['width'] * $alignment, 'height' => $page['height'] * $alignment, 'places' => $places];
            $left = $over;
        }

        return $pages;
    }

    /**
     * The smallest page that holds exactly these textures. No single order of placing is best for
     * every mix, and the handful of textures on a page is quickly packed, so several are tried.
     *
     * @param non-empty-list<int|string> $keys in the order they filled the largest page
     * @param array<array{0: int, 1: int}> $cells
     * @param array<non-empty-list<array{w: int, h: int, lo: list<int>, hi: list<int>, sum: int}>> $shapes
     * @return array{0: list<int|string>, 1: array{width: int, height: int, places: list<array{0: int, 1: int, 2: int}>}}
     *         the keys in the order of the places
     */
    private static function shrink(array $keys, array $cells, array $shapes, int $max, AtlasPageShape $shape): array
    {
        $area = 0;
        $widest = 1;
        foreach ($keys as $key) {
            $area += $cells[$key][0] * $cells[$key][1];
            $widest = max($widest, $cells[$key][0]);
        }
        $orders = [$keys];
        // By area, by width and by the longer edge.
        foreach ([
            array_map(static fn(array $size): int => $size[0] * $size[1], $cells),
            array_map(static fn(array $size): int => $size[0], $cells),
            array_map(static fn(array $size): int => max($size), $cells),
        ] as $measure) {
            $order = $keys;
            // Stable: equal textures keep the order they came in.
            usort($order, static fn(int|string $a, int|string $b): int => $measure[$b] <=> $measure[$a]);
            $orders[] = $order;
        }
        $best = null;
        foreach ($orders as $order) {
            $held = [];
            foreach ($order as $key) {
                $held[] = $shapes[$key];
            }
            $page = SkylinePacker::smallestPage($held, $area, $widest, $max, 1, $shape, 1, true);
            if ($page !== null && ($best === null || $page['width'] * $page['height'] < $best[1]['width'] * $best[1]['height'])) {
                $best = [$order, $page];
            }
        }

        return $best ?? throw new \LogicException('AtlasPagePacker: a filled page cannot be packed again.');
    }
}
