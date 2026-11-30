<?php

declare(strict_types=1);

namespace PHPolygon\UI;

use PHPolygon\Math\Rect;

/**
 * Where a hint box goes next to the thing it explains: centred over the anchor,
 * under it when there is no room above, and always pushed into the free area. All
 * values share one screen coordinate space (y down).
 */
final class CalloutPlacement
{
    private function __construct() {}

    /**
     * @param Rect $anchor what is explained; a point is a rect without size
     * @param float $gapAbove distance between the box and the anchor's top when it sits above
     * @param float $gapBelow distance between the anchor's bottom and the box when it sits below
     * @param Rect $free the area the box has to stay in (the screen minus bars and panels). A box
     *     larger than the area starts at its left / top edge.
     */
    public static function place(Rect $anchor, float $width, float $height, Rect $free, float $gapAbove, float $gapBelow): Rect
    {
        $x = max($free->x, min($free->right() - $width, $anchor->x + $anchor->width / 2 - $width / 2));
        $y = $anchor->y - $height - $gapAbove;
        if ($y < $free->y) {
            $y = $anchor->bottom() + $gapBelow;
        }
        $y = max($free->y, min($free->bottom() - $height, $y));

        return new Rect($x, $y, $width, $height);
    }
}
