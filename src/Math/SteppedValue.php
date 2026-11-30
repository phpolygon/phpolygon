<?php

declare(strict_types=1);

namespace PHPolygon\Math;

use InvalidArgumentException;

/**
 * The arithmetic of a minus / plus control over a whole number: steps land on
 * multiples of the step size, so a crooked start value (a computed default, a
 * remainder) turns into round values after the first press, and the result stays
 * within its range.
 */
final class SteppedValue
{
    private function __construct() {}

    /**
     * $current moved by $steps steps of $step: up from the multiple at or below it,
     * down from the multiple at or above it, then clamped to $min..$max. When $max
     * lies below $min, the result is $max (what is left is less than the smallest
     * regular amount). $steps = 0 only clamps.
     */
    public static function step(int $current, int $steps, int $step, int $min = 0, int $max = PHP_INT_MAX): int
    {
        if ($step < 1) {
            throw new InvalidArgumentException("SteppedValue: the step must be at least 1, got {$step}.");
        }
        $next = $current;
        if ($steps !== 0) {
            $quotient = intdiv($current, $step);
            $remainder = $current % $step;
            // Floor going up, ceiling going down (also for negative values).
            if ($steps > 0 && $remainder < 0) {
                $quotient--;
            } elseif ($steps < 0 && $remainder > 0) {
                $quotient++;
            }
            // A target beyond the integers saturates (checked before it is computed).
            if ($steps > 0 && $quotient > intdiv(PHP_INT_MAX, $step) - $steps) {
                $next = PHP_INT_MAX;
            } elseif ($steps < 0 && $quotient < intdiv(PHP_INT_MIN, $step) - $steps) {
                $next = PHP_INT_MIN;
            } else {
                $next = ($quotient + $steps) * $step;
            }
        }

        return max(min($min, $max), min($max, $next));
    }
}
