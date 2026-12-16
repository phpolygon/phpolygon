<?php

declare(strict_types=1);

namespace PHPolygon\Staging\Grid;

/** Where a {@see GridTimeline} is at a moment. */
final readonly class GridPose
{
    /**
     * @param float  $x        column, fractional while driving
     * @param float  $z        row, fractional while driving
     * @param float  $yaw      radians relative to the start heading
     * @param string $action   tag of the move under way, else of the last finished one; '' before the first
     * @param float  $progress 0..1 of the move under way (1 once it is over, 0 before the first)
     * @param int    $index    index of that move in {@see GridTimeline::$moves}; -1 before the first
     */
    public function __construct(
        public float $x,
        public float $z,
        public float $yaw,
        public string $action = '',
        public float $progress = 0.0,
        public int $index = -1,
    ) {
    }

    /** Whether the move under way is not over yet. */
    public function moving(): bool
    {
        return $this->index >= 0 && $this->progress < 1.0;
    }
}
