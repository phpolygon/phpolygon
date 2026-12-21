<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Rendering\Color;
use PHPolygon\Testing\GdRenderer2D;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The software renderer (what headless menu screenshots use) draws all four edges of a rounded outline with a tiny
 * radius, the square-corner look of a menu panel. The php-vio renderer is checked in
 * `tests/Rendering/VioRoundedOutlineEdgesTest.php`.
 */
#[RequiresPhpExtension('gd')]
final class MenuOutlineEdgesTest extends TestCase
{
    public function testEveryEdgeIsDrawnForRadiiFromZeroToThree(): void
    {
        foreach ([0.0, 0.5, 1.0, 2.0, 3.0] as $radius) {
            foreach ([1.0, 2.0] as $lineWidth) {
                $renderer = new GdRenderer2D(80, 80);
                $renderer->clear(Color::rgba(0, 0, 0));
                $renderer->drawRoundedRectOutline(10.0, 10.0, 40.0, 40.0, $radius, Color::rgba(255, 255, 255), $lineWidth);
                $image = $renderer->getImage();
                $lit = static fn(int $x, int $y): bool => (imagecolorat($image, $x, $y) & 0xFF) > 127;
                $label = "radius $radius, line width $lineWidth";
                self::assertTrue($lit(30, 10), "top edge, $label");
                self::assertTrue($lit(30, 49), "bottom edge, $label");
                self::assertTrue($lit(10, 30), "left edge, $label");
                self::assertTrue($lit(49, 30), "right edge, $label");
            }
        }
    }
}
