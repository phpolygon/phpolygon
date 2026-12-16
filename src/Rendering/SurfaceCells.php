<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/** What {@see SurfaceVariation} varies from: a tile grid in world metres, or the cells of a normal pattern. */
enum SurfaceCells: int
{
    /** The game's own tile grid ({@see SurfaceVariation::$tileX} x `$tileZ`, turned by `$yaw` about the origin). */
    case Tiles = 0;

    /** The bricks of the 'bricks' normal pattern. */
    case Bricks = 1;

    /** The cells of the 'hexagons' normal pattern (a skewed grid). */
    case Hexagons = 2;

    /** The irregular slabs of the 'cracked' normal pattern. */
    case Cracked = 3;
}
