<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry\Atlas;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\Atlas\AtlasPagePacker;
use PHPolygon\Geometry\Atlas\AtlasPageShape;

final class AtlasPagePackerTest extends TestCase
{
    /** @return array<string, array{0: int, 1: int}> a fixed mix of texture sizes, as atlases of one model have them */
    private static function sizes(): array
    {
        $sizes = [];
        for ($i = 0; $i < 60; $i++) {
            $sizes["part$i"] = [32 + 8 * (($i * 37) % 53), 24 + 8 * (($i * 23) % 41)];
        }

        return $sizes;
    }

    /** @return iterable<string, array{0: AtlasPageShape}> */
    public static function shapes(): iterable
    {
        yield 'aligned' => [AtlasPageShape::Aligned];
        yield 'power of two' => [AtlasPageShape::PowerOfTwo];
        yield 'square power of two' => [AtlasPageShape::SquarePowerOfTwo];
    }

    #[DataProvider('shapes')]
    public function testEveryTextureLiesOnOnePageWithoutOverlap(AtlasPageShape $shape): void
    {
        $sizes = self::sizes();
        $pages = AtlasPagePacker::pack($sizes, 1024, $shape);

        $placed = [];
        foreach ($pages as $page) {
            self::assertLessThanOrEqual(1024, max($page['width'], $page['height']));
            if ($shape === AtlasPageShape::Aligned) {
                self::assertSame(0, $page['width'] % 8);
                self::assertSame(0, $page['height'] % 8);
            } else {
                self::assertSame(0, $page['width'] & ($page['width'] - 1));
                self::assertSame(0, $page['height'] & ($page['height'] - 1));
            }
            if ($shape === AtlasPageShape::SquarePowerOfTwo) {
                self::assertSame($page['width'], $page['height']);
            }
            $rects = [];
            foreach ($page['places'] as $key => [$x, $y]) {
                [$w, $h] = $sizes[$key];
                self::assertSame(0, $x % 8);
                self::assertSame(0, $y % 8);
                self::assertTrue($x >= 0 && $y >= 0 && $x + $w <= $page['width'] && $y + $h <= $page['height'], "$key leaves its page");
                foreach ($rects as [$ox, $oy, $ow, $oh]) {
                    self::assertFalse($x < $ox + $ow && $ox < $x + $w && $y < $oy + $oh && $oy < $y + $h, "$key overlaps");
                }
                $rects[] = [$x, $y, $w, $h];
                $placed[] = $key;
            }
        }
        sort($placed);
        $all = array_keys($sizes);
        sort($all);
        self::assertSame($all, $placed);
        self::assertEquals($pages, AtlasPagePacker::pack($sizes, 1024, $shape));
    }

    public function testAlignedPagesAreWellFilled(): void
    {
        $sizes = self::sizes();
        $used = $page = 0;
        foreach ($sizes as [$w, $h]) {
            $used += $w * $h;
        }
        foreach (AtlasPagePacker::pack($sizes, 1024) as $p) {
            $page += $p['width'] * $p['height'];
        }

        self::assertGreaterThan(0.8, $used / $page);
    }

    /** Power of two squares waste nothing when placed with care: the small ones belong in the gaps. */
    public function testSquaresOfManySizesLeaveNoNeedlessPage(): void
    {
        $edges = [
            512, 256, 512, 512, 512, 512, 512, 256, 256, 256, 256, 512, 512, 256, 512, 512, 512, 256,
            512, 128, 512, 256, 256, 512, 256, 512, 512, 512, 256, 512, 128, 512, 256, 256, 512,
        ];
        $pages = AtlasPagePacker::pack(array_map(static fn(int $edge): array => [$edge, $edge], $edges), 2048, AtlasPageShape::PowerOfTwo);

        $area = 0;
        foreach ($pages as $page) {
            $area += $page['width'] * $page['height'];
        }
        // 6.1 million texels of squares: one full page and one half page hold them.
        self::assertLessThanOrEqual(2048 * 2048 + 2048 * 1024, $area);
    }

    public function testASingleTextureGetsAPageOfItsOwnSize(): void
    {
        self::assertSame(
            [['width' => 200, 'height' => 96, 'places' => [7 => [0, 0]]]],
            AtlasPagePacker::pack([7 => [200, 96]]),
        );
    }

    public function testNothingToPack(): void
    {
        self::assertSame([], AtlasPagePacker::pack([]));
    }

    public function testATextureLargerThanThePageIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AtlasPagePacker::pack([[2048, 16]], 1024);
    }
}
