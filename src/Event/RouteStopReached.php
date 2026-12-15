<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/** A {@see \PHPolygon\Component\RouteFollower} started dwelling at a stop. */
final class RouteStopReached
{
    public function __construct(
        public readonly int $entityId,
        /** Index of the stop; for a transport 0 = source, 1 = destination. */
        public readonly int $stopIndex,
    ) {
    }
}
