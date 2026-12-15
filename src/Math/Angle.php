<?php

declare(strict_types=1);

namespace PHPolygon\Math;

/** Angles in radians. */
final class Angle
{
    /** $a brought into [-pi, pi). */
    public static function wrap(float $a): float
    {
        $r = fmod($a + M_PI, 2.0 * M_PI);

        return ($r < 0.0 ? $r + 2.0 * M_PI : $r) - M_PI;
    }

    /** $from moved toward $to by at most $max (>= 0), the short way round. Not wrapped: $from + the step. */
    public static function turn(float $from, float $to, float $max): float
    {
        $diff = self::wrap($to - $from);
        $max = max(0.0, $max);

        return $from + max(-$max, min($max, $diff));
    }

    /** World heading of the horizontal direction (dx, dz): 0 looks along +Z, pi/2 along +X. */
    public static function heading(float $dx, float $dz): float
    {
        return atan2($dx, $dz);
    }
}
