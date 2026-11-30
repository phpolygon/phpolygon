<?php

declare(strict_types=1);

namespace PHPolygon\Simulation;

/**
 * Deterministic in-game calendar: whole ticks of a fixed length in game minutes.
 *
 * A running game feeds real frame time into {@see advance()} and runs its rules
 * once per tick that became due; headless runs and tests call {@see step()}.
 * Pause and speed only change how many ticks become due, never what one tick
 * means, so a run gives the same result at every speed. This is game time -
 * {@see \PHPolygon\Runtime\Clock} measures wall-clock time.
 */
final class GameClock
{
    private const int MINUTES_PER_DAY = 1440;

    private int $tick = 0;
    private float $pending = 0.0;
    private float $speed = 1.0;
    private bool $paused = false;

    /**
     * @param int $minutesPerTick game minutes one tick stands for; must divide a day evenly
     * @param float $ticksPerSecond ticks due per real second at speed 1
     * @param int $maxTicksPerAdvance upper bound per call, so a stalled frame does not replay for ever
     */
    public function __construct(
        public readonly int $minutesPerTick = 1,
        public readonly float $ticksPerSecond = 1.0,
        public readonly int $maxTicksPerAdvance = 240,
    ) {
        if ($minutesPerTick < 1 || self::MINUTES_PER_DAY % $minutesPerTick !== 0) {
            throw new \InvalidArgumentException("A day is not a whole number of ticks of {$minutesPerTick} minutes");
        }
        if ($ticksPerSecond <= 0.0 || $maxTicksPerAdvance < 1) {
            throw new \InvalidArgumentException('Tick rate and tick limit must be positive');
        }
    }

    public function pause(): void
    {
        $this->paused = true;
    }

    public function resume(): void
    {
        $this->paused = false;
    }

    public function isPaused(): bool
    {
        return $this->paused;
    }

    public function setSpeed(float $speed): void
    {
        if ($speed <= 0.0) {
            throw new \InvalidArgumentException('Speed must be positive; use pause() to stop the clock');
        }
        $this->speed = $speed;
    }

    public function speed(): float
    {
        return $this->speed;
    }

    /**
     * How many ticks became due during $seconds of real time. The caller runs
     * its rules once and calls {@see step()} once for each of them. Time beyond
     * the per-call limit is dropped.
     */
    public function advance(float $seconds): int
    {
        if ($this->paused || $seconds <= 0.0) {
            return 0;
        }

        $this->pending += $seconds * $this->speed * $this->ticksPerSecond;
        // The epsilon keeps e.g. ten steps of 0.1 from ending one tick short.
        $due = (int) floor($this->pending + 1e-9);
        if ($due > $this->maxTicksPerAdvance) {
            $this->pending = 0.0;

            return $this->maxTicksPerAdvance;
        }
        $this->pending = max(0.0, $this->pending - $due);

        return $due;
    }

    /** Move to the next tick. */
    public function step(): void
    {
        $this->tick++;
    }

    /** Ticks since the start of the calendar. */
    public function tick(): int
    {
        return $this->tick;
    }

    public function ticksPerDay(): int
    {
        return intdiv(self::MINUTES_PER_DAY, $this->minutesPerTick);
    }

    /** Day of the calendar, starting at 0. */
    public function day(): int
    {
        return intdiv($this->tick, $this->ticksPerDay());
    }

    public function minuteOfDay(): int
    {
        return ($this->tick % $this->ticksPerDay()) * $this->minutesPerTick;
    }

    public function hourOfDay(): int
    {
        return intdiv($this->minuteOfDay(), 60);
    }

    public function isFirstTickOfDay(): bool
    {
        return $this->tick % $this->ticksPerDay() === 0;
    }

    public function isLastTickOfDay(): bool
    {
        return ($this->tick + 1) % $this->ticksPerDay() === 0;
    }

    /** @return array{tick: int, speed: float, paused: bool} */
    public function toArray(): array
    {
        return ['tick' => $this->tick, 'speed' => $this->speed, 'paused' => $this->paused];
    }

    /** @param array{tick: int, speed: float, paused: bool} $data output of {@see toArray()} */
    public function restore(array $data): void
    {
        $this->setSpeed($data['speed']);
        $this->tick = max(0, $data['tick']);
        $this->paused = $data['paused'];
        $this->pending = 0.0;
    }
}
