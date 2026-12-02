<?php

declare(strict_types=1);

namespace PHPolygon\UI;

use PHPolygon\Math\Rect;

/**
 * Where a popup list goes next to the control that opened it: under it with the
 * right edges flush, above it when there is no room below, and always inside the
 * free area. All values share one screen coordinate space (y down).
 */
final class PopupPlacement
{
    private function __construct() {}

    /**
     * @param Rect $anchor the control that opened the popup
     * @param float $height the height the popup would like to have
     * @param Rect $free the area the popup has to stay in
     * @return Rect the popup; its height is smaller than $height when neither side of the anchor
     *     has that much room (the larger side is used then and the caller scrolls)
     */
    public static function place(Rect $anchor, float $width, float $height, Rect $free, float $gap = 2.0): Rect
    {
        $width = min($width, $free->width);
        $x = max($free->x, min($free->right() - $width, $anchor->right() - $width));

        $below = max(0.0, $free->bottom() - $anchor->bottom() - $gap);
        $above = max(0.0, $anchor->y - $free->y - $gap);
        $useBelow = $height <= $below || ($height > $above && $below >= $above);
        $height = min($height, $useBelow ? $below : $above);
        $y = $useBelow ? $anchor->bottom() + $gap : $anchor->y - $gap - $height;

        return new Rect($x, $y, $width, $height);
    }
}
