<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/** A demonstration of {@see \PHPolygon\System\StagedSceneSystem} is over and its key settled (or the state was dropped). */
final class StagedDemonstrationFinished
{
    public function __construct(
        public readonly string $key,
        /** True when it did not play to its end: the player left, reduced motion, a restore or a cleared world. */
        public readonly bool $cut,
    ) {
    }
}
