<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

/** The numbers of one equipment tier of a transport. All of them come from the game. */
final class TransportEquipment
{
    public function __construct(
        /** Items per trip (at least 1). */
        public readonly int $capacity,
        /** Seconds to load one item. */
        public readonly float $loadSeconds,
        /** Seconds to unload one item. */
        public readonly float $unloadSeconds,
        /** Driving speed, m/s (above 0). */
        public readonly float $speed,
        /** m/s², 0 = full speed at once. */
        public readonly float $acceleration = 0.0,
    ) {
        if ($capacity < 1 || $speed <= 0.0 || $loadSeconds < 0.0 || $unloadSeconds < 0.0 || $acceleration < 0.0) {
            throw new \InvalidArgumentException('Transport equipment needs a capacity >= 1, a speed > 0 and no negative times or acceleration');
        }
    }

    /** @return list<float> */
    public function toList(): array
    {
        return [(float) $this->capacity, $this->loadSeconds, $this->unloadSeconds, $this->speed, $this->acceleration];
    }

    /** @param array<int, float|int> $list as of {@see toList()} */
    public static function fromList(array $list): self
    {
        return new self((int) ($list[0] ?? 0), (float) ($list[1] ?? 0.0), (float) ($list[2] ?? 0.0), (float) ($list[3] ?? 0.0), (float) ($list[4] ?? 0.0));
    }
}
