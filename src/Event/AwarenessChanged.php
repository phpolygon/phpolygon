<?php

declare(strict_types=1);

namespace PHPolygon\Event;

use PHPolygon\Component\AwarenessState;
use PHPolygon\Math\Vec3;

/** An {@see \PHPolygon\Component\Awareness} went from one state to another. */
final class AwarenessChanged
{
    public function __construct(
        public readonly int $entityId,
        public readonly AwarenessState $previous,
        public readonly AwarenessState $state,
        /** The last known position of the opponent at that moment. */
        public readonly ?Vec3 $position,
    ) {
    }
}
