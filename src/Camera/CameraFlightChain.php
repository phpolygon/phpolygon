<?php

declare(strict_types=1);

namespace PHPolygon\Camera;

use InvalidArgumentException;

/**
 * Several {@see CameraFlight}s flown one after the other as a single shot list, each with its
 * own duration. Between two segments the camera either cuts (`blendIn` = 0) or glides: the
 * next segment's first `blendIn` seconds are a smoothstep blend from the previous segment's
 * final pose to its own pose at that moment. Pure: `poseAt($elapsed)` depends on time alone.
 *
 * A segment with `$seconds` longer than the flight needs simply rests on the last pose (a
 * flight clamps at t = 1), so a chain can also hold a pose while a voice line finishes.
 */
final class CameraFlightChain
{
    /** @var list<array{flight: CameraFlight, seconds: float, blendIn: float, start: float}> */
    private array $segments = [];

    private float $total = 0.0;

    /**
     * @param list<array{flight: CameraFlight, seconds: float, blendIn?: float}> $segments
     */
    public function __construct(array $segments)
    {
        if ($segments === []) {
            throw new InvalidArgumentException('CameraFlightChain needs at least one segment.');
        }
        $start = 0.0;
        foreach ($segments as $i => $s) {
            $seconds = $s['seconds'];
            $blend = $s['blendIn'] ?? 0.0;
            if (!is_finite($seconds) || $seconds <= 0.0) {
                throw new InvalidArgumentException("Segment {$i}: seconds must be finite and > 0.");
            }
            if (!is_finite($blend) || $blend < 0.0 || $blend > $seconds) {
                throw new InvalidArgumentException("Segment {$i}: blendIn must be within 0..seconds.");
            }
            $this->segments[] = ['flight' => $s['flight'], 'seconds' => $seconds, 'blendIn' => $i === 0 ? 0.0 : $blend, 'start' => $start];
            $start += $seconds;
        }
        $this->total = $start;
    }

    public function totalDuration(): float
    {
        return $this->total;
    }

    public function segmentCount(): int
    {
        return count($this->segments);
    }

    /** Start time of segment `$i`. */
    public function segmentStart(int $i): float
    {
        return $this->segments[$i]['start'] ?? throw new InvalidArgumentException("No segment {$i}.");
    }

    /** Index of the segment playing at `$elapsed` (clamped to the chain). */
    public function segmentAt(float $elapsed): int
    {
        $found = 0;
        foreach ($this->segments as $i => $s) {
            if ($elapsed >= $s['start']) {
                $found = $i;
            } else {
                break;
            }
        }
        return $found;
    }

    public function poseAt(float $elapsed): CameraPose
    {
        $elapsed = max(0.0, min($this->total, $elapsed));
        $i = $this->segmentAt($elapsed);
        $s = $this->segments[$i];
        $local = $elapsed - $s['start'];
        $pose = $s['flight']->evaluate($local / $s['seconds']);
        if ($i > 0 && $s['blendIn'] > 0.0 && $local < $s['blendIn']) {
            $prev = $this->segments[$i - 1]['flight']->evaluate(1.0);
            $u = $local / $s['blendIn'];
            $pose = CameraPose::lerp($prev, $pose, $u * $u * (3.0 - 2.0 * $u));
        }
        return $pose;
    }
}
