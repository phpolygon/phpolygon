<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/** A {@see \PHPolygon\Component\TransportRun} put items down at its destination. */
final class TransportDelivered
{
    public function __construct(
        public readonly int $entityId,
        /** Items put down since the last update. */
        public readonly int $count,
        /** Items at the destination in total. */
        public readonly int $delivered,
    ) {
    }
}
