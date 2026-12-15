<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/**
 * A {@see \PHPolygon\Component\RouteFollower} came to a stand because something is in its
 * way. Emitted again after a load if it still is.
 */
final class RouteBlocked
{
    public function __construct(
        public readonly int $entityId,
        public readonly int $obstacleId,
    ) {
    }
}
