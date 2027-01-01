<?php

declare(strict_types=1);

namespace PHPolygon\Timeline;

use InvalidArgumentException;

/**
 * One subtitle on a clock: the key of its line, when it appears and for how long. It holds a key rather
 * than a text, so the language is whatever the game resolves it with at the moment of drawing.
 */
final class SubtitleCue
{
    public function __construct(
        public readonly string $key,
        public readonly float $start,
        public readonly float $seconds,
    ) {
        if ($key === '') {
            throw new InvalidArgumentException('Subtitle key must not be empty.');
        }
        if (!is_finite($start) || $start < 0.0 || !is_finite($seconds) || $seconds <= 0.0) {
            throw new InvalidArgumentException("Subtitle '{$key}' needs a start >= 0 and a length > 0.");
        }
    }

    public function end(): float
    {
        return $this->start + $this->seconds;
    }

    /** How far through its time the line is at `$t`, 0..1. */
    public function progress(float $t): float
    {
        return max(0.0, min(1.0, ($t - $this->start) / $this->seconds));
    }
}
