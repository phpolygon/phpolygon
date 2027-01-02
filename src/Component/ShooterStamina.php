<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Breath of a first-person {@see ShooterController}: sprinting drains it, a jump may cost some, and it
 * comes back after a short rest. Run dry, no sprint starts until {@see $recovery} is reached again.
 * Without this component a shooter never tires. All times are fixed ticks.
 */
#[Serializable]
#[Category('Gameplay')]
class ShooterStamina extends AbstractComponent
{
    #[Property]
    public float $capacity;

    /** Lost per sprinting tick. */
    #[Property]
    public float $drainPerTick;

    /** Gained per resting tick. */
    #[Property]
    public float $regenPerTick;

    /** Ticks after the last sprint or jump before it comes back. */
    #[Property]
    public int $regenDelayTicks;

    /** Price of one jump; with less left the jump does not happen. */
    #[Property]
    public float $jumpCost;

    /** After running dry a sprint starts again from this value. */
    #[Property]
    public float $recovery;

    // --- runtime state ---

    #[Hidden]
    public float $value;

    #[Hidden]
    public bool $exhausted = false;

    #[Hidden]
    public int $resting = 0;

    public function __construct(
        float $capacity = 100.0,
        float $drainPerTick = 0.4,
        float $regenPerTick = 0.3,
        int $regenDelayTicks = 60,
        float $jumpCost = 0.0,
        float $recovery = 25.0,
    ) {
        $this->capacity = $capacity;
        $this->drainPerTick = $drainPerTick;
        $this->regenPerTick = $regenPerTick;
        $this->regenDelayTicks = $regenDelayTicks;
        $this->jumpCost = $jumpCost;
        $this->recovery = $recovery;
        $this->value = $capacity;
    }

    /** 0 empty to 1 full. */
    public function fraction(): float
    {
        return $this->capacity > 0.0 ? max(0.0, min(1.0, $this->value / $this->capacity)) : 0.0;
    }

    /** Takes the price of an effort and starts the rest anew. */
    public function spend(float $amount): void
    {
        if ($amount <= 0.0) {
            return;
        }
        $this->value -= $amount;
        $this->resting = $this->regenDelayTicks;
        if ($this->value <= 1e-9) {
            $this->value = 0.0;
            $this->exhausted = true;
        }
    }

    /** One tick without effort. */
    public function rest(): void
    {
        if ($this->resting > 0) {
            $this->resting--;

            return;
        }
        $this->value = min($this->capacity, $this->value + $this->regenPerTick);
        if ($this->value >= min($this->recovery, $this->capacity)) {
            $this->exhausted = false;
        }
    }
}
