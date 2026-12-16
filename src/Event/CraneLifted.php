<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/** A crane has attached the load of a job ({@see \PHPolygon\Component\Crane}): take it from where it stood. */
final class CraneLifted
{
    public function __construct(
        public readonly int $craneId,
        public readonly string $tag,
    ) {
    }
}
