<?php

declare(strict_types=1);

namespace PHPolygon\Staging\Grid;

/**
 * One move of something on a grid: from a cell to a cell, turning from one heading to another. `$action` is a tag of the game
 * (the engine gives it no meaning beyond finding its duration and reporting it); `$seconds` overrides the duration.
 * Yaws are radians relative to the start heading, positive turning counter-clockwise seen from above, as
 * {@see \PHPolygon\Math\Quaternion::fromAxisAngle()} about +Y does: a right turn is negative.
 */
final readonly class GridMove
{
    public function __construct(
        public int $fromX,
        public int $fromZ,
        public int $toX,
        public int $toZ,
        public float $yawFrom = 0.0,
        public float $yawTo = 0.0,
        public string $action = '',
        public ?float $seconds = null,
    ) {
    }

    public function drives(): bool
    {
        return $this->fromX !== $this->toX || $this->fromZ !== $this->toZ;
    }

    public function turns(): bool
    {
        return $this->yawFrom !== $this->yawTo;
    }
}
