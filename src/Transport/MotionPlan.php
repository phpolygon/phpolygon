<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

/**
 * Motion along a route as a pure function of one clock: the same parameters and the same
 * clock always give the same place, so saving the clock saves the motion.
 */
interface MotionPlan
{
    public function sample(float $clock): RouteSample;

    /** Upper bound of the plan's speed, metres per clock second. */
    public function maxSpeed(): float;
}
