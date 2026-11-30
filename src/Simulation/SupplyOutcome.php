<?php

declare(strict_types=1);

namespace PHPolygon\Simulation;

/** What one tick of {@see SupplyFailover} did. */
final readonly class SupplyOutcome
{
    /**
     * @param array<int, int|null> $suppliers For each circuit's load, the key of the circuit
     *     supplying it this tick, or null if nothing does.
     * @param list<int> $cascaded Circuits which tripped only because of load they took over.
     */
    public function __construct(
        public array $suppliers,
        public array $cascaded,
    ) {
    }
}
