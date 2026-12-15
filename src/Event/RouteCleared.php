<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/** The way of a blocked {@see \PHPolygon\Component\RouteFollower} is free again. */
final class RouteCleared
{
    public function __construct(
        public readonly int $entityId,
    ) {
    }
}
