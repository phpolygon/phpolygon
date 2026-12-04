<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Atlas;

/**
 * How a chart may be turned inside its projection plane. Charts are only ever turned, never
 * mirrored. Tangent frames built from the UVs (screen derivatives, per-triangle tangents)
 * follow any turn; a texture painted from the surface position does too. Only content that
 * assumes the texture axes to be world axes needs {@see self::None}.
 */
enum ChartRotation
{
    /** u and v run along the axes of {@see ChartAtlas::plane()}. */
    case None;
    /** Multiples of 90 degrees. */
    case QuarterTurns;
    /** Any angle: every chart is first turned into its smallest rectangle. */
    case Free;
}
