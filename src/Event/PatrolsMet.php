<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/** Two {@see \PHPolygon\Component\WaypointPatrol}s got together at points of the same meeting name. */
final class PatrolsMet
{
    public function __construct(
        public readonly string $meeting,
        /** @var list<int> entity ids of everybody standing there, both sides */
        public readonly array $entityIds,
    ) {
    }
}
