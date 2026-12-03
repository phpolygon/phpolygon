<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Widget;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\NullRenderer2D;
use PHPolygon\Rendering\TextLineMetrics;
use PHPolygon\Rendering\TextLineMetricsRenderer2DInterface;

/**
 * A recording renderer with made-up font metrics: text with a character outside ASCII
 * is a tall script (ascent 1.3, descent 0.7, pitch 2.0 times the size), anything else a
 * Latin line (pitch 1.2). TOP puts the baseline 0.6 below y, the align height is 0.9.
 */
final class LineMetricsRenderer extends NullRenderer2D implements TextLineMetricsRenderer2DInterface
{
    /** @var list<array{string, float, float}> text, x, y of every drawText() */
    public array $texts = [];

    public bool $active = true;

    public function textLineMetrics(string $text, float $size, string $font = ''): ?TextLineMetrics
    {
        if (!$this->active) {
            return null;
        }
        $tall = preg_match('/[^\x00-\x7F]/', $text) === 1;

        return new TextLineMetrics(
            $size,
            ($tall ? 1.3 : 0.95) * $size,
            ($tall ? 0.7 : 0.25) * $size,
            ($tall ? 2.0 : 1.2) * $size,
            0.6 * $size,
            0.9 * $size,
        );
    }

    public function drawText(string $text, float $x, float $y, float $size, Color $color): void
    {
        $this->texts[] = [$text, $x, $y];
    }
}
