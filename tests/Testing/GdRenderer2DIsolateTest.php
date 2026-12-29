<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Testing;

use PHPolygon\Rendering\Text\BidiOrder;
use PHPolygon\Testing\GdRenderer2D;
use PHPUnit\Framework\TestCase;

/** GD draws left to right and has no glyph for an isolate control: it must not see one. */
final class GdRenderer2DIsolateTest extends TestCase
{
    public function testIsolateControlsTakeNoRoom(): void
    {
        if (!function_exists('imagettfbbox')) {
            self::markTestSkipped('GD without FreeType');
        }
        $renderer = new GdRenderer2D(200, 50);
        $renderer->loadFont('ui', __DIR__ . '/../../resources/fonts/Inter-Regular.ttf');
        $renderer->setFont('ui');

        self::assertSame(
            $renderer->measureText('[a;b;]', 14.0)->width,
            $renderer->measureText(BidiOrder::isolateLtr('[a;b;]'), 14.0)->width,
        );
    }
}
