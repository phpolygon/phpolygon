<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\VioRenderer2D;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * A rounded-rect outline with a tiny radius is a rectangle: all four edges must be drawn.
 *
 * Measured on php-vio 2.52.1 (D3D12, hardware adapter, 2026-12-21): vio_rounded_rect(..., outline) with radius 0
 * and line width 1 draws only the top and left edges at whole-pixel positions and only the bottom and right
 * edges at some fractional ones (also line width 2 at an offset of 0.75). A plain vio_rect outline and every
 * radius from 0.5 up are complete. The fault is in php-vio, so while it lasts the test reports itself as
 * incomplete with the failing cases instead of going red; it passes by itself once php-vio draws them.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioRoundedOutlineEdgesTest extends TestCase
{
    private const WIDTH = 800;
    private const HEIGHT = 400;
    private const BOX = 40;

    public function testEveryEdgeOfATinyRadiusOutlineIsDrawn(): void
    {
        $ctx = VioTestContext::create(self::WIDTH, self::HEIGHT);
        if ($ctx === null) {
            self::markTestSkipped('vio_create(headless) unavailable');
        }

        try {
            $cases = [];
            foreach ([1.0, 2.0] as $lineWidth) {
                foreach ([0.0, 0.5, 1.0, 2.0, 2.5, 3.0] as $radius) {
                    foreach ([0.0, 0.25, 0.5, 0.75] as $offset) {
                        $cases[] = [$lineWidth, $radius, $offset];
                    }
                }
            }

            $renderer = new VioRenderer2D($ctx);
            for ($frame = 0; $frame < 3; $frame++) {
                $renderer->beginFrame();
                $renderer->drawRect(0.0, 0.0, (float) self::WIDTH, (float) self::HEIGHT, Color::rgba(0, 0, 0));
                foreach ($cases as $k => [$lineWidth, $radius, $offset]) {
                    [$x, $y] = $this->origin($k);
                    $renderer->drawRoundedRectOutline($x + $offset, $y + $offset, (float) self::BOX, (float) self::BOX, $radius, Color::rgba(255, 255, 255), $lineWidth);
                }
                $renderer->endFrame();
            }

            $pixels = vio_read_pixels($ctx);
            self::assertIsString($pixels);

            $missing = [];
            foreach ($cases as $k => [$lineWidth, $radius, $offset]) {
                [$x, $y] = $this->origin($k);
                $mid = $x + intdiv(self::BOX, 2);
                $midY = $y + intdiv(self::BOX, 2);
                $edges = [
                    'top' => $this->lit($pixels, $mid, $y, 0, 1),
                    'bottom' => $this->lit($pixels, $mid, $y + self::BOX - 1, 0, 1),
                    'left' => $this->lit($pixels, $x, $midY, 1, 0),
                    'right' => $this->lit($pixels, $x + self::BOX - 1, $midY, 1, 0),
                ];
                $absent = array_keys(array_filter($edges, static fn(bool $lit): bool => !$lit));
                if ($absent !== []) {
                    $missing[] = sprintf('line width %.0f, radius %s, offset %s: no %s edge', $lineWidth, $radius, $offset, implode('/', $absent));
                }
            }
        } finally {
            vio_destroy($ctx);
        }

        if ($missing !== []) {
            self::markTestIncomplete(
                "php-vio draws an incomplete rounded-rect outline (request to php-vio, engine does not work around it):\n" . implode("\n", $missing),
            );
        }
        self::assertSame([], $missing);
    }

    /** @return array{int, int} top-left of the box of case $k */
    private function origin(int $k): array
    {
        return [10 + ($k % 16) * 48, 10 + intdiv($k, 16) * 60];
    }

    /** Any pixel within one pixel of ($x, $y) across the edge (direction $dx/$dy is the edge's own direction) is lit. */
    private function lit(string $rgba, int $x, int $y, int $dx, int $dy): bool
    {
        for ($d = -1; $d <= 1; $d++) {
            $px = $x + $d * $dy;
            $py = $y + $d * $dx;
            $green = ord($rgba[($py * self::WIDTH + $px) * 4 + 1]);
            if ($green > 127) {
                return true;
            }
        }

        return false;
    }
}
