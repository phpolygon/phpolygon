<?php

declare(strict_types=1);

namespace PHPolygon\Streaming;

/**
 * Per-frame install budget (milliseconds and bytes) that one or several streamers draw from.
 *
 * A game that streams more than one kind of unit (cells and the blocks inside them, say) gives every streamer the same
 * `FrameBudget`, calls {@see begin()} once at the start of the frame, and the streamers charge what they install: the
 * second one sees what the first left. A streamer that is not given one owns a private budget and begins it itself.
 *
 * The rule {@see allows()} implements is the one the streamers always had: the first install of a frame goes through
 * whatever its size (so a big unit cannot starve), later ones only while the byte budget and the time budget last. One
 * install is not interruptible and can overshoot; the budget only decides whether to start the next one.
 */
final class FrameBudget
{
    /** @var \Closure(): int */
    private \Closure $clock;

    private int $startNs = 0;

    private int $usedBytes = 0;

    private int $items = 0;

    /**
     * @param float                $ms    milliseconds of install work per frame
     * @param int                  $bytes bytes installed per frame
     * @param (\Closure(): int)|null $clock nanoseconds (default `hrtime(true)`); tests inject a fake one
     */
    public function __construct(
        private float $ms = 2.0,
        private int $bytes = 8 * 1024 * 1024,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => hrtime(true);
        $this->startNs = ($this->clock)();
    }

    /** Start a frame: the clock is read, the usage is zero. */
    public function begin(): void
    {
        $this->startNs = ($this->clock)();
        $this->usedBytes = 0;
        $this->items = 0;
    }

    /** Change the limits (a quality setting); the frame in progress keeps what it has used. */
    public function setLimits(float $ms, int $bytes): void
    {
        $this->ms = $ms;
        $this->bytes = $bytes;
    }

    public function limitMs(): float
    {
        return $this->ms;
    }

    public function limitBytes(): int
    {
        return $this->bytes;
    }

    /** Whether an install of $bytes may start now: always for the first of the frame, else within bytes and time. */
    public function allows(int $bytes): bool
    {
        if ($this->items === 0) {
            return true;
        }

        return $this->usedBytes + $bytes <= $this->bytes && !$this->timeIsUp();
    }

    /** Whether the time budget is used up (the byte budget is not consulted). */
    public function timeIsUp(): bool
    {
        return ($this->clock)() - $this->startNs >= (int) ($this->ms * 1_000_000);
    }

    /** Record an install of $bytes (call after {@see allows()} said yes and the work is done or started). */
    public function charge(int $bytes): void
    {
        $this->usedBytes += $bytes;
        $this->items++;
    }

    public function usedBytes(): int
    {
        return $this->usedBytes;
    }

    /** Installs charged this frame. */
    public function items(): int
    {
        return $this->items;
    }

    public function remainingBytes(): int
    {
        return max(0, $this->bytes - $this->usedBytes);
    }

    public function elapsedNs(): int
    {
        return ($this->clock)() - $this->startNs;
    }

    public function remainingNs(): int
    {
        return max(0, (int) ($this->ms * 1_000_000) - $this->elapsedNs());
    }
}
