<?php

declare(strict_types=1);

namespace PHPolygon\UI;

/**
 * Moves a scroll region on its own, for credits and other long read-along text.
 * Pure: feed it the region's current offset each frame and hand the result to
 * {@see UIContext::setScrollOffset()} before {@see UIContext::beginScroll()}.
 * An offset it did not produce itself counts as the player scrolling and pauses it.
 */
final class AutoScroll
{
    private float $wait;

    private ?float $last = null;

    public function __construct(
        private readonly float $pixelsPerSecond,
        private readonly float $startDelay = 1.5,
        private readonly float $resumeDelay = 3.0,
    ) {
        $this->wait = $startDelay;
    }

    /**
     * @param bool $still never move on its own (reduced motion); the player scrolls by hand
     */
    public function advance(float $seconds, float $offset, float $maxOffset, bool $still = false): float
    {
        if ($this->last !== null && abs($offset - $this->last) > 0.5) {
            $this->wait = $this->resumeDelay;
        } elseif (!$still) {
            if ($this->wait > 0.0) {
                $this->wait -= $seconds;
            } else {
                $offset += $this->pixelsPerSecond * $seconds;
            }
        }

        return $this->last = max(0.0, min($offset, $maxOffset));
    }

    public function reset(): void
    {
        $this->wait = $this->startDelay;
        $this->last = null;
    }
}
