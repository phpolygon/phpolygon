<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/**
 * Where a menu panel sits inside the usable screen (the screen minus {@see MenuStyle::$safeInsets}, minus
 * {@see MenuStyle::$margin} on every side). `$x` and `$y` are fractions of the free room: 0 = against the left / top
 * margin, 0.5 = centred, 1 = against the right / bottom margin; `$offsetX` and `$offsetY` shift the result in logical
 * pixels. The panel is kept inside the usable screen whenever it fits.
 *
 * Without an anchor a menu uses {@see MenuPlacement} (left or centred, always vertically centred), as before.
 */
final class MenuAnchor
{
    public function __construct(
        public readonly float $x = 0.5,
        public readonly float $y = 0.5,
        public readonly float $offsetX = 0.0,
        public readonly float $offsetY = 0.0,
    ) {}

    public static function center(float $offsetX = 0.0, float $offsetY = 0.0): self
    {
        return new self(0.5, 0.5, $offsetX, $offsetY);
    }

    /** Against the left margin; $y = 0 top, 0.5 middle, 1 bottom. */
    public static function left(float $y = 0.5, float $offsetX = 0.0, float $offsetY = 0.0): self
    {
        return new self(0.0, $y, $offsetX, $offsetY);
    }

    /** Against the right margin; $y = 0 top, 0.5 middle, 1 bottom. */
    public static function right(float $y = 0.5, float $offsetX = 0.0, float $offsetY = 0.0): self
    {
        return new self(1.0, $y, $offsetX, $offsetY);
    }
}
