<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/** A crane has set down the load of a job ({@see \PHPolygon\Component\Crane}): put it where it belongs. */
final class CraneDelivered
{
    public function __construct(
        public readonly int $craneId,
        public readonly string $tag,
    ) {
    }
}
