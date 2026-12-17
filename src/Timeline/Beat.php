<?php

declare(strict_types=1);

namespace PHPolygon\Timeline;

use InvalidArgumentException;

/** One entry of a {@see BeatSchedule}: an id, a group (e.g. act), an optional spoken-line key and a minimum length. */
final class Beat
{
    public function __construct(
        public readonly string $id,
        public readonly int $group,
        public readonly ?string $key,
        public readonly float $minSeconds,
    ) {
        if ($id === '') {
            throw new InvalidArgumentException('Beat id must not be empty.');
        }
        if (!is_finite($minSeconds) || $minSeconds < 0.0) {
            throw new InvalidArgumentException("Beat '{$id}' minimum must be finite and >= 0.");
        }
    }
}
