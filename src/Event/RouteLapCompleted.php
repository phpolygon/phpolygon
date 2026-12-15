<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/**
 * A {@see \PHPolygon\Component\RouteFollower} on a looping or back-and-forth route finished a lap. Dispatched
 * after a queued route ({@see \PHPolygon\Component\RouteFollower::queueRoute()}) has been taken over.
 */
final class RouteLapCompleted
{
    public function __construct(
        public readonly int $entityId,
        /** Laps done in total, this one included. */
        public readonly int $laps,
        /** Whether a queued route replaced the route at this wrap. */
        public readonly bool $routeChanged = false,
    ) {
    }
}
