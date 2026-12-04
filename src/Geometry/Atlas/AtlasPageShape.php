<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Atlas;

/** Which page sizes an atlas may have. */
enum AtlasPageShape
{
    /** Width and height are multiples of {@see ChartAtlasOptions::$alignment}: the fullest pages. */
    case Aligned;
    /** Width and height are powers of two, independently. */
    case PowerOfTwo;
    /** One power of two for both edges. */
    case SquarePowerOfTwo;
}
