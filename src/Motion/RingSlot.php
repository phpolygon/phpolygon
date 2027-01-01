<?php

declare(strict_types=1);

namespace PHPolygon\Motion;

/** One pooled piece of a {@see SegmentRing}: which stretch of the path it stands for right now. */
final class RingSlot
{
    /**
     * @param int   $slot     the pooled piece, 0..count-1
     * @param int   $index    number of the stretch along the path; choose its dressing by this. A change
     *                        means the piece jumped a full ring ahead or back
     * @param float $distance where the stretch starts along the path
     * @param bool  $visible  false outside the range the ring covers
     */
    public function __construct(
        public readonly int $slot,
        public readonly int $index,
        public readonly float $distance,
        public readonly bool $visible,
    ) {}
}
