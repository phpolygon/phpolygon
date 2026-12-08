<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

use PHPolygon\Math\Vec3;

/**
 * One cross-section of a {@see TubeLoftMesh}: a closed, smooth ring around
 * $center, in the plane across the path. $up and $down are its radii toward and
 * away from the tube's reference "up" direction, $sidePos and $sideNeg those
 * toward and away from the side axis (tangent × up). All radii are ≥ 0.
 *
 * Unequal radii give an egg-like section that is fuller on one side – the pad
 * under a fingertip, a horn flattened below – with no crease where the halves
 * meet (the blend of {@see LoftRing::pointAt()}).
 *
 * $boxiness squares the section off (a superellipse): 0 = round, 0.5 = a rounded
 * slab that keeps its thickness out to the edges – a palm, a strap, a blade.
 */
final class TubeStation
{
    public function __construct(
        public readonly Vec3 $center,
        public readonly float $sidePos,
        public readonly float $sideNeg,
        public readonly float $up,
        public readonly float $down,
        public readonly float $boxiness = 0.0,
    ) {
    }

    /** A plain ellipse: $side across, $thickness toward and away from "up". */
    public static function ellipse(Vec3 $center, float $side, float $thickness): self
    {
        return new self($center, $side, $side, $thickness, $thickness);
    }
}
