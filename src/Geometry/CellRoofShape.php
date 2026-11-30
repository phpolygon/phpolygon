<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

/** The pitched shapes of a {@see CellRoof}. */
enum CellRoofShape: string
{
    /** One slope, rising with z (v). */
    case Shed = 'shed';
    /** Two slopes; the ridge runs along the longer side of the footprint. */
    case Gable = 'gable';
}
