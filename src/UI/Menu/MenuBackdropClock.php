<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Motion\MotionTime;

/**
 * The time a {@see MenuBackdrop} runs on: seconds since the menu opened, standing still at 0 while the player has
 * reduced motion on ({@see MotionTime::reduced()}, the engine's `EffectRegistry::reducedMotion()`). Call
 * {@see advance()} once per frame with the frame time; {@see reset()} when the menu opens again.
 */
final class MenuBackdropClock
{
    private float $elapsed = 0.0;

    public function advance(float $dt): void
    {
        if (!MotionTime::reduced() && $dt > 0.0) {
            $this->elapsed += $dt;
        }
    }

    public function reset(): void
    {
        $this->elapsed = 0.0;
    }

    /** Seconds the backdrop shows; always 0 under reduced motion, so the still frame is the same every time. */
    public function time(): float
    {
        return MotionTime::reduced() ? 0.0 : $this->elapsed;
    }

    public function reducedMotion(): bool
    {
        return MotionTime::reduced();
    }
}
