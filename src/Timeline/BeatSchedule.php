<?php

declare(strict_types=1);

namespace PHPolygon\Timeline;

use InvalidArgumentException;

/**
 * An ordered list of beats on one clock, where a beat that carries a spoken line holds
 * for as long as that line is long. Pure value object (no audio, locale or wall clock),
 * so it is testable headless; the game feeds it real clip lengths per language.
 *
 * A beat is as long as `leadIn + lineSeconds + tail`, never shorter than its own minimum
 * (the time its picture needs). A beat without a key, or whose key has no known length,
 * simply uses its minimum. Picture and voice therefore share one clock: a line starts
 * `leadIn` seconds after its beat starts and ends before the next beat begins.
 */
final class BeatSchedule
{
    /** @var list<array{id: string, group: int, key: ?string, start: float, len: float}> */
    private array $beats = [];

    /** @var array<string, int> beat id => index */
    private array $index = [];

    private float $total = 0.0;

    /**
     * @param list<Beat>           $beats       in play order, unique ids
     * @param array<string, float> $lineSeconds spoken key => line duration in seconds
     * @param float                $leadIn      a line starts this long after its beat starts
     * @param float                $tail        breath between the end of a line and the next beat
     */
    public function __construct(
        array $beats,
        array $lineSeconds = [],
        private readonly float $leadIn = 0.15,
        private readonly float $tail = 0.45,
    ) {
        if ($beats === []) {
            throw new InvalidArgumentException('BeatSchedule needs at least one beat.');
        }
        $start = 0.0;
        foreach ($beats as $i => $beat) {
            if (isset($this->index[$beat->id])) {
                throw new InvalidArgumentException("Duplicate beat id '{$beat->id}'.");
            }
            $len = $beat->minSeconds;
            $seconds = $beat->key !== null ? ($lineSeconds[$beat->key] ?? null) : null;
            if ($seconds !== null && $seconds > 0.0) {
                $len = max($len, $this->leadIn + $seconds + $this->tail);
            }
            $this->beats[] = ['id' => $beat->id, 'group' => $beat->group, 'key' => $beat->key, 'start' => $start, 'len' => $len];
            $this->index[$beat->id] = $i;
            $start += $len;
        }
        $this->total = $start;
    }

    public function total(): float
    {
        return $this->total;
    }

    public function has(string $id): bool
    {
        return isset($this->index[$id]);
    }

    public function start(string $id): float
    {
        return $this->beat($id)['start'];
    }

    public function length(string $id): float
    {
        return $this->beat($id)['len'];
    }

    public function end(string $id): float
    {
        $b = $this->beat($id);
        return $b['start'] + $b['len'];
    }

    /** Start of the first beat of `$group`, or the total when there is none. */
    public function groupStart(int $group): float
    {
        foreach ($this->beats as $beat) {
            if ($beat['group'] === $group) {
                return $beat['start'];
            }
        }
        return $this->total;
    }

    /** The beat a spoken key belongs to (null: none). */
    public function beatOfKey(string $key): ?string
    {
        foreach ($this->beats as $beat) {
            if ($beat['key'] === $key) {
                return $beat['id'];
            }
        }
        return null;
    }

    /**
     * When each line starts on the clock (key => seconds).
     *
     * @return array<string, float>
     */
    public function voiceCues(): array
    {
        $cues = [];
        foreach ($this->beats as $beat) {
            if ($beat['key'] !== null) {
                $cues[$beat['key']] = $beat['start'] + $this->leadIn;
            }
        }
        return $cues;
    }

    /**
     * The beat at time `$t` with its local time and progress 0..1. Past the end it is
     * the last beat at progress 1; before 0 the first beat at 0.
     *
     * @return array{id: string, group: int, key: ?string, start: float, len: float, local: float, p: float}
     */
    public function at(float $t): array
    {
        $current = $this->beats[0];
        foreach ($this->beats as $beat) {
            if ($t >= $beat['start']) {
                $current = $beat;
            } else {
                break;
            }
        }
        $local = max(0.0, min($current['len'], $t - $current['start']));

        return $current + ['local' => $local, 'p' => $current['len'] > 0.0 ? $local / $current['len'] : 1.0];
    }

    /** @return array{id: string, group: int, key: ?string, start: float, len: float} */
    private function beat(string $id): array
    {
        $i = $this->index[$id] ?? null;
        if ($i === null) {
            throw new InvalidArgumentException("Unknown beat '{$id}'.");
        }
        return $this->beats[$i];
    }
}
