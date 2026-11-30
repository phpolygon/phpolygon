<?php

declare(strict_types=1);

namespace PHPolygon\Math;

use InvalidArgumentException;

/**
 * Fixed scatter values from a string key: the same key always gives the same value,
 * without any generator state. For looks that must be stable across runs (colours,
 * turns, offsets of props) and must not draw from a game's own random stream. Put
 * the seed and the thing into the key, e.g. "$seed:lamp:$index:turn".
 *
 * The value is the first 48 bits of xxh64 of the key; it is stable across
 * platforms. Not for cryptography.
 */
final class KeyedRandom
{
    private function __construct() {}

    /** An integer from 0 to $below - 1. */
    public static function int(string $key, int $below): int
    {
        if ($below < 1) {
            throw new InvalidArgumentException("KeyedRandom: the bound must be at least 1, got {$below}.");
        }

        return (int) (hexdec(substr(hash('xxh64', $key), 0, 12)) % $below);
    }

    /** A number from $from to $to, both included, in 10000 equal steps. */
    public static function between(string $key, float $from, float $to): float
    {
        return $from + ($to - $from) * self::int($key, 10001) / 10000;
    }
}
