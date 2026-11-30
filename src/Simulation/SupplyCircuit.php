<?php

declare(strict_types=1);

namespace PHPolygon\Simulation;

use InvalidArgumentException;

/**
 * A supply with limited capacity that trips when it is overloaded: power,
 * water, cooling or anything else measured as demand per tick.
 *
 * Capacity is a base value plus a limited number of equally sized modules.
 * The caller feeds the demand of one tick with {@see draw()}. Demand above the
 * capacity trips the circuit, which then stays down for a fixed number of ticks
 * (including the tick that tripped it). {@see fail()} takes it down from outside,
 * for a defect the caller decides on. What loses supply, and what that costs,
 * is up to the caller. Units are the caller's.
 */
final class SupplyCircuit
{
    private int $modules = 0;
    private int $outageLeft = 0;
    private int $trips = 0;
    private int $faults = 0;
    private bool $lockedOut = false;

    public function __construct(
        public readonly float $baseCapacity,
        public readonly float $moduleCapacity = 0.0,
        public readonly int $maxModules = 0,
        public readonly int $outageTicks = 1,
    ) {
        if ($baseCapacity < 0.0 || $moduleCapacity < 0.0 || $maxModules < 0) {
            throw new InvalidArgumentException('Capacities and the module limit must not be negative.');
        }
        if ($outageTicks < 1) {
            throw new InvalidArgumentException('An outage lasts at least one tick.');
        }
    }

    public function capacity(): float
    {
        return $this->baseCapacity + $this->modules * $this->moduleCapacity;
    }

    public function modules(): int
    {
        return $this->modules;
    }

    public function canAddModule(): bool
    {
        return $this->modules < $this->maxModules;
    }

    /** @return bool False if the circuit already holds all modules. */
    public function addModule(): bool
    {
        if (!$this->canAddModule()) {
            return false;
        }
        $this->modules++;

        return true;
    }

    /**
     * Feeds the demand of one tick.
     *
     * @return bool Whether the circuit supplies this tick.
     */
    public function draw(float $demand): bool
    {
        if ($this->outageLeft > 0) {
            $this->outageLeft--;

            return false;
        }
        if ($demand > $this->capacity()) {
            $this->trips++;
            $this->outageLeft = $this->outageTicks - 1;
            $this->lockedOut = false;

            return false;
        }

        return true;
    }

    /**
     * Takes the circuit down for the next ticks, whatever the demand. A longer
     * outage already running is not shortened.
     */
    public function fail(int $ticks): void
    {
        if ($ticks < 1) {
            throw new InvalidArgumentException('An outage lasts at least one tick.');
        }
        if ($this->outageLeft === 0) {
            $this->lockedOut = false;
        }
        $this->faults++;
        $this->outageLeft = max($this->outageLeft, $ticks);
    }

    /** How often the circuit has been failed from outside. */
    public function faults(): int
    {
        return $this->faults;
    }

    /** Ticks after the last drawn one for which the circuit stays down. */
    public function remainingOutage(): int
    {
        return $this->outageLeft;
    }

    /**
     * Keeps the load of the running outage from being handed to another circuit
     * (see {@see SupplyFailover}). Without a running outage this does nothing.
     */
    public function lockOut(): void
    {
        $this->lockedOut = $this->outageLeft > 0;
    }

    public function isLockedOut(): bool
    {
        return $this->lockedOut && $this->outageLeft > 0;
    }

    /** How often the circuit has tripped. */
    public function trips(): int
    {
        return $this->trips;
    }

    /** @return array{modules: int, outageLeft: int, trips: int, faults: int, lockedOut: bool} */
    public function toArray(): array
    {
        return [
            'modules' => $this->modules,
            'outageLeft' => $this->outageLeft,
            'trips' => $this->trips,
            'faults' => $this->faults,
            'lockedOut' => $this->lockedOut,
        ];
    }

    /** @param array{modules: int, outageLeft: int, trips: int, faults: int, lockedOut: bool} $state */
    public function restore(array $state): void
    {
        $this->modules = max(0, min($this->maxModules, $state['modules']));
        $this->outageLeft = max(0, $state['outageLeft']);
        $this->trips = max(0, $state['trips']);
        $this->faults = max(0, $state['faults']);
        $this->lockedOut = $state['lockedOut'];
    }
}
