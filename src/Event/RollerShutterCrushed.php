<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/**
 * The curtain of a crushing {@see \PHPolygon\Component\RollerShutter} came down on a body.
 * Once per body and closing; dispatched by {@see \PHPolygon\System\RollerShutterSystem}.
 */
final class RollerShutterCrushed
{
    public function __construct(
        public readonly int $gateId,
        public readonly int $bodyId,
        /** Damage applied to the body's Health; 0 if it has none (or could not be hurt just now). */
        public readonly float $damage,
    ) {
    }
}
