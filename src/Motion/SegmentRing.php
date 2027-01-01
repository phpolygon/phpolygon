<?php

declare(strict_types=1);

namespace PHPolygon\Motion;

use InvalidArgumentException;

/**
 * A few equal pieces that stand in for an endless stretch: the pieces around the vehicle, reused as it
 * travels. Pure arithmetic on the distance, without history, so a jump in distance is as good as a step.
 * Place each piece with {@see PassingTrack::piece()} and show it through {@see PassingTrack::at()}.
 *
 * Choose `count` and `behind` so that a piece jumps only out of sight: the jump is a teleport, and a
 * renderer with motion vectors sees it as one frame of very fast motion.
 */
final class SegmentRing
{
    /**
     * @param float  $behind distance behind the vehicle that stays covered
     * @param ?float $from   no piece before this distance along the path
     * @param ?float $to     no piece past this distance
     */
    public function __construct(
        private readonly int $count,
        private readonly float $segmentLength,
        private readonly float $behind,
        private readonly ?float $from = null,
        private readonly ?float $to = null,
    ) {
        if ($count < 1 || $segmentLength <= 0.0 || $behind < 0.0) {
            throw new InvalidArgumentException('SegmentRing needs a piece, a length > 0 and behind >= 0.');
        }
    }

    /** @return list<RingSlot> one per pooled piece, in slot order */
    public function slots(float $travelled): array
    {
        $first = (int) floor(($travelled - $this->behind) / $this->segmentLength);
        $slots = [];
        for ($slot = 0; $slot < $this->count; $slot++) {
            $index = $first + ((($slot - $first) % $this->count) + $this->count) % $this->count;
            $distance = $index * $this->segmentLength;
            $visible = ($this->from === null || $distance >= $this->from - 1e-9)
                && ($this->to === null || $distance + $this->segmentLength <= $this->to + 1e-9);
            $slots[] = new RingSlot($slot, $index, $distance, $visible);
        }

        return $slots;
    }
}
