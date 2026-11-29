<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/**
 * {@see \PHPolygon\System\StagedSceneSystem} began to demonstrate a progress key. Followed by
 * exactly one {@see StagedDemonstrationFinished} or {@see StagedProgressReverted} for that key.
 */
final class StagedDemonstrationStarted
{
    public function __construct(
        public readonly string $key,
        /** Seconds the demonstration is going to last. */
        public readonly float $duration,
    ) {
    }
}
