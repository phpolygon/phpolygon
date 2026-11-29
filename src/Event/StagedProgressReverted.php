<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/**
 * A key that {@see \PHPolygon\System\StagedSceneSystem} showed as reached (settled or in its
 * demonstration) is no longer reached: its parts return to the rest state.
 */
final class StagedProgressReverted
{
    public function __construct(
        public readonly string $key,
    ) {
    }
}
