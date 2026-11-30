<?php

declare(strict_types=1);

namespace PHPolygon\Camera;

use PHPolygon\Math\Vec2;

/** A press and release that moved no camera, reported by {@see CameraPointerControl::update()}. */
final readonly class PointerClick
{
    /** @param Vec2 $position pointer at the release */
    public function __construct(
        public int $button,
        public Vec2 $position,
    ) {}
}
