<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

/** Where a {@see MotionPlan} is at one moment of its clock. */
final class RouteSample
{
    public function __construct(
        /** Metres along the route. */
        public readonly float $distance,
        /** Metres driven in total, both directions adding up. */
        public readonly float $travel,
        /** Driving (or arrived) towards growing distances. */
        public readonly bool $forward,
        /** Metres per second of the undisturbed plan. */
        public readonly float $speed,
        /** Metres left to the next halt; INF on a circuit without stops. */
        public readonly float $toNextStop,
        /** Clock seconds left on the current drive leg; 0 while halted, INF on a circuit without stops. */
        public readonly float $secondsToLegEnd,
        /** Index of the stop the plan is dwelling at, or null. */
        public readonly ?int $stopIndex = null,
        /** 0..1 through the current dwell. */
        public readonly float $dwellProgress = 0.0,
        /** Clock seconds left of the current dwell. */
        public readonly float $dwellLeft = 0.0,
        /** The plan has nothing left to do. */
        public readonly bool $finished = false,
    ) {
    }

    public function isDwelling(): bool
    {
        return $this->stopIndex !== null;
    }
}
