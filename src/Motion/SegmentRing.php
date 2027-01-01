<?php

declare(strict_types=1);

namespace PHPolygon\Motion;

use InvalidArgumentException;

/**
 * A few equal pieces that stand in for an endless stretch: the pieces around the vehicle, reused as it
 * travels. Pure arithmetic on the distance, without history, so a jump in distance is as good as a step.
 * Place each piece with {@see PassingTrack::piece()} and show it through {@see PassingTrack::at()}.
 *
 * The pieces are counted from `from` (else from the start of the path). One that reaches past `from` or
 * `to` is hidden, so a stretch that is no multiple of the piece length ends in a gap: {@see fitted()}
 * chooses a length that has none.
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

    /**
     * A ring whose pieces cover `$from`..`$to` from end to end: the longest length up to `$longestSegment`
     * that divides the stretch evenly. Model the pieces with {@see segmentLength()}.
     */
    public static function fitted(int $count, float $longestSegment, float $behind, float $from, float $to): self
    {
        if ($longestSegment <= 0.0 || $to <= $from) {
            throw new InvalidArgumentException('SegmentRing needs a length > 0 and a stretch from..to.');
        }
        $pieces = (int) ceil(($to - $from) / $longestSegment - 1e-9);

        return new self($count, ($to - $from) / max(1, $pieces), $behind, $from, $to);
    }

    public function segmentLength(): float
    {
        return $this->segmentLength;
    }

    /** @return list<RingSlot> one per pooled piece, in slot order */
    public function slots(float $travelled): array
    {
        $origin = $this->from ?? 0.0;
        $first = (int) floor(($travelled - $this->behind - $origin) / $this->segmentLength);
        $slots = [];
        for ($slot = 0; $slot < $this->count; $slot++) {
            $index = $first + ((($slot - $first) % $this->count) + $this->count) % $this->count;
            $distance = $origin + $index * $this->segmentLength;
            $visible = ($this->from === null || $distance >= $this->from - 1e-9)
                && ($this->to === null || $distance + $this->segmentLength <= $this->to + 1e-9);
            $slots[] = new RingSlot($slot, $index, $distance, $visible);
        }

        return $slots;
    }
}
