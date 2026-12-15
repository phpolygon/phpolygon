<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

/**
 * The timetable of a route with stops: drive legs that start and end at rest (trapezoidal
 * speed profile) and dwells in between, in closed form over the clock.
 *
 * A stop with 0 seconds still halts the plan for an instant but is never reported as a
 * dwell. A looping route with stops starts its clock at its first stop (the one with the
 * smallest distance); a looping route without stops cruises at constant speed from 0.
 * A back-and-forth route turns around when it is back at the start and when it leaves the
 * end, so a load carried from start to end is never turned around.
 */
final class RouteTimetable implements MotionPlan
{
    private const float EPSILON = 1e-9;

    private readonly float $length;

    private readonly float $speed;

    private readonly float $acceleration;

    /**
     * @var list<array{dwell: bool, start: float, duration: float, from: float, metres: float, forward: bool, stop: int, travel: float}>
     */
    private array $legs = [];

    private float $period = 0.0;

    private float $periodTravel = 0.0;

    private bool $cruise = false;

    /**
     * @param list<array{0: float, 1: float}> $stops [distance along the route, seconds]; a sample's stop index is the index here
     * @param float $speed cruising speed, m/s
     * @param float $acceleration m/s², also braking; 0 = full speed at once
     */
    public function __construct(
        float $length,
        array $stops,
        float $speed,
        float $acceleration = 0.0,
        private readonly RouteEnd $end = RouteEnd::Once,
    ) {
        $this->length = max(0.0, $length);
        $this->speed = max(0.0, $speed);
        $this->acceleration = max(0.0, $acceleration);
        if ($this->length <= 0.0 || $this->speed <= 0.0) {
            return;
        }

        /** @var list<array{0: float, 1: float, 2: int}> $sorted */
        $sorted = [];
        foreach ($stops as $index => [$distance, $seconds]) {
            $distance = max(0.0, min($this->length, $distance));
            // On a circuit the end is the start.
            if ($end === RouteEnd::Loop && $distance >= $this->length) {
                $distance = 0.0;
            }
            $sorted[] = [$distance, max(0.0, $seconds), $index];
        }
        usort($sorted, static fn (array $a, array $b): int => [$a[0], $a[2]] <=> [$b[0], $b[2]]);

        match ($end) {
            RouteEnd::Once => $this->buildOnce($sorted),
            RouteEnd::Loop => $this->buildLoop($sorted),
            RouteEnd::PingPong => $this->buildPingPong($sorted),
        };
    }

    public function maxSpeed(): float
    {
        return $this->speed;
    }

    /** Clock seconds of one round (of the whole route for {@see RouteEnd::Once}). */
    public function period(): float
    {
        return $this->period;
    }

    /** Clock seconds of one lap: the period, or the time round a circuit driven at constant speed. */
    public function lapSeconds(): float
    {
        if ($this->cruise) {
            return $this->length / $this->speed;
        }

        return $this->period;
    }

    /**
     * Laps completed at $clock: whole rounds of a looping or back-and-forth route; 0 for a route driven once
     * (it has no second round) and for one that cannot move.
     */
    public function lapAt(float $clock): int
    {
        $seconds = $this->lapSeconds();
        if ($this->end === RouteEnd::Once || $seconds <= 0.0) {
            return 0;
        }

        return (int) floor((max(0.0, $clock) + self::EPSILON) / $seconds);
    }

    public function sample(float $clock): RouteSample
    {
        $clock = max(0.0, $clock);
        if ($this->cruise) {
            $travel = $this->speed * $clock;

            return new RouteSample(fmod($travel, $this->length), $travel, true, $this->speed, INF, INF);
        }
        if ($this->period <= 0.0) {
            return new RouteSample(0.0, 0.0, true, 0.0, 0.0, 0.0, finished: true);
        }
        if ($this->end === RouteEnd::Once && $clock >= $this->period - self::EPSILON) {
            $last = $this->legs[count($this->legs) - 1];
            $distance = $last['from'] + ($last['dwell'] ? 0.0 : $last['metres']);

            return new RouteSample($distance, $this->periodTravel, true, 0.0, 0.0, 0.0, finished: true);
        }

        $round = $this->end === RouteEnd::Once ? 0.0 : floor(($clock + self::EPSILON) / $this->period);
        $local = max(0.0, $clock - $round * $this->period);
        $leg = $this->legs[count($this->legs) - 1];
        foreach ($this->legs as $candidate) {
            if ($local < $candidate['start'] + $candidate['duration'] - self::EPSILON) {
                $leg = $candidate;
                break;
            }
        }
        $into = max(0.0, min($leg['duration'], $local - $leg['start']));
        $travel = $round * $this->periodTravel + $leg['travel'];

        if ($leg['dwell']) {
            return new RouteSample(
                $this->wrap($leg['from']),
                $travel,
                $leg['forward'],
                0.0,
                0.0,
                0.0,
                $leg['stop'],
                $into / $leg['duration'],
                $leg['duration'] - $into,
            );
        }

        [$metres, $speed] = $this->profile($into, $leg['metres'], $leg['duration']);

        return new RouteSample(
            $this->wrap($leg['from'] + ($leg['forward'] ? $metres : -$metres)),
            $travel + $metres,
            $leg['forward'],
            $speed,
            max(0.0, $leg['metres'] - $metres),
            $leg['duration'] - $into,
        );
    }

    private function wrap(float $distance): float
    {
        if ($this->end !== RouteEnd::Loop) {
            return max(0.0, min($this->length, $distance));
        }

        return $distance >= $this->length ? $distance - $this->length : $distance;
    }

    /** @param list<array{0: float, 1: float, 2: int}> $stops */
    private function buildOnce(array $stops): void
    {
        $at = 0.0;
        foreach ($stops as [$distance, $seconds, $index]) {
            $this->drive($at, $distance);
            $this->dwell($distance, $seconds, $index, true);
            $at = $distance;
        }
        $this->drive($at, $this->length);
    }

    /** @param list<array{0: float, 1: float, 2: int}> $stops */
    private function buildLoop(array $stops): void
    {
        if ($stops === []) {
            $this->cruise = true;

            return;
        }
        $at = $stops[0][0];
        foreach ($stops as [$distance, $seconds, $index]) {
            $this->drive($at, $distance);
            $this->dwell($distance, $seconds, $index, true);
            $at = $distance;
        }
        $this->drive($at, $stops[0][0] + $this->length);
    }

    /** @param list<array{0: float, 1: float, 2: int}> $stops */
    private function buildPingPong(array $stops): void
    {
        $at = 0.0;
        foreach ($stops as [$distance, $seconds, $index]) {
            $this->drive($at, $distance);
            // At the start it already faces the way out; at the end it still faces the way it came.
            $this->dwell($distance, $seconds, $index, true);
            $at = $distance;
        }
        $this->drive($at, $this->length);
        $at = $this->length;
        foreach (array_reverse($stops) as [$distance, $seconds, $index]) {
            if ($distance <= 0.0 || $distance >= $this->length) {
                continue;
            }
            $this->drive($at, $distance);
            $this->dwell($distance, $seconds, $index, false);
            $at = $distance;
        }
        $this->drive($at, 0.0);
    }

    private function drive(float $from, float $to): void
    {
        $metres = abs($to - $from);
        if ($metres <= self::EPSILON) {
            return;
        }
        $duration = $this->duration($metres);
        $this->legs[] = [
            'dwell' => false, 'start' => $this->period, 'duration' => $duration, 'from' => $from,
            'metres' => $metres, 'forward' => $to > $from, 'stop' => -1, 'travel' => $this->periodTravel,
        ];
        $this->period += $duration;
        $this->periodTravel += $metres;
    }

    private function dwell(float $at, float $seconds, int $stop, bool $forward): void
    {
        if ($seconds <= 0.0) {
            return;
        }
        $this->legs[] = [
            'dwell' => true, 'start' => $this->period, 'duration' => $seconds, 'from' => $at,
            'metres' => 0.0, 'forward' => $forward, 'stop' => $stop, 'travel' => $this->periodTravel,
        ];
        $this->period += $seconds;
    }

    private function duration(float $metres): float
    {
        $v = $this->speed;
        $a = $this->acceleration;
        if ($a <= 0.0) {
            return $metres / $v;
        }

        return $metres >= $v * $v / $a ? $metres / $v + $v / $a : 2.0 * sqrt($metres / $a);
    }

    /**
     * Metres covered and speed $t seconds into a leg.
     *
     * @return array{0: float, 1: float}
     */
    private function profile(float $t, float $metres, float $duration): array
    {
        $a = $this->acceleration;
        if ($a <= 0.0) {
            return [min($metres, $this->speed * $t), $this->speed];
        }
        $ramp = min($this->speed / $a, $duration * 0.5);
        $peak = $a * $ramp;
        if ($t < $ramp) {
            return [0.5 * $a * $t * $t, $a * $t];
        }
        if ($t <= $duration - $ramp) {
            return [0.5 * $peak * $ramp + $peak * ($t - $ramp), $peak];
        }
        $left = max(0.0, $duration - $t);

        return [$metres - 0.5 * $a * $left * $left, $a * $left];
    }
}
