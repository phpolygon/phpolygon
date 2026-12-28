<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/** A {@see \PHPolygon\Component\WaypointPatrol} (for a group: all of it) got to a point of its route. */
final class PatrolPointReached
{
    public function __construct(
        /** The leader of the group, or the lone walker. */
        public readonly int $entityId,
        public readonly int $index,
    ) {
    }
}
