<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * A 2D renderer that can say which line box a text needs from the metrics of its
 * fonts. Optional, so a renderer (or a game's decorator) without it keeps the
 * size-based estimates; a decorator that wraps such a renderer forwards it.
 */
interface TextLineMetricsRenderer2DInterface
{
    /**
     * The line box of $text at $size in the fonts that draw it: $font (the current
     * font when '' or unknown) and the fallbacks that claim characters of the text.
     * Null while the renderer lays text out by size alone - then callers keep their
     * own estimates.
     */
    public function textLineMetrics(string $text, float $size, string $font = ''): ?TextLineMetrics;
}
