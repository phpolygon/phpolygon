<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/**
 * A {@see \PHPolygon\Component\RouteFollower} finished dwelling and drives on (a ferry casts off). To keep it at the stop
 * until something is done, switch its run channel off on {@see RouteStopReached} and on again later.
 */
final class RouteStopLeft
{
    public function __construct(
        public readonly int $entityId,
        /** Index of the stop it left; for a transport 0 = source, 1 = destination. */
        public readonly int $stopIndex,
    ) {
    }
}