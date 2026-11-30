<?php

declare(strict_types=1);

namespace PHPolygon\Simulation;

use InvalidArgumentException;

/**
 * Draws one tick from several {@see SupplyCircuit}s that back each other up.
 *
 * Every circuit has its own load. A circuit that cannot supply this tick (still
 * in an outage, or overloaded by its own load) hands its load to the working
 * circuit with the most spare capacity. The hand-over is automatic and not
 * checked for room: if the receiving circuit is then overloaded, it trips and
 * takes its own load and everything it took over down with it.
 *
 * After such a cascade the circuits involved are locked out: until its running
 * outage ends, none of them hands its load over again. Otherwise the first one
 * to recover would take over the others and trip right away, forever.
 *
 * To take a circuit down for a defect, call {@see SupplyCircuit::fail()} before
 * the draw.
 */
final class SupplyFailover
{
    /**
     * @param array<int, SupplyCircuit> $circuits
     * @param array<int, float> $demands Demand of each circuit's own load, with the same keys.
     */
    public static function draw(array $circuits, array $demands): SupplyOutcome
    {
        if (array_diff_key($circuits, $demands) !== [] || array_diff_key($demands, $circuits) !== []) {
            throw new InvalidArgumentException('Every circuit needs exactly one demand.');
        }

        $working = [];
        $down = [];
        foreach ($circuits as $key => $circuit) {
            if ($circuit->remainingOutage() > 0 || $demands[$key] > $circuit->capacity()) {
                $down[] = $key;
            } else {
                $working[$key] = $demands[$key];
            }
        }

        $takenOverBy = [];
        foreach ($down as $key) {
            $lockedOut = $circuits[$key]->isLockedOut();
            // Counts the outage down, or trips the circuit on its own overload.
            $circuits[$key]->draw($demands[$key]);
            if ($lockedOut || $working === []) {
                continue;
            }
            $spare = [];
            foreach ($working as $candidate => $load) {
                $spare[$candidate] = $circuits[$candidate]->capacity() - $load;
            }
            $receiver = array_search(max($spare), $spare, true);
            $working[$receiver] += $demands[$key];
            $takenOverBy[$key] = $receiver;
        }

        $suppliers = array_fill_keys(array_keys($circuits), null);
        $cascaded = [];
        foreach ($working as $key => $load) {
            if ($circuits[$key]->draw($load)) {
                $suppliers[$key] = $key;
                foreach (array_keys($takenOverBy, $key, true) as $taken) {
                    $suppliers[$taken] = $key;
                }
            } else {
                $cascaded[] = $key;
                foreach ([$key, ...array_keys($takenOverBy, $key, true)] as $involved) {
                    $circuits[$involved]->lockOut();
                }
            }
        }

        return new SupplyOutcome($suppliers, $cascaded);
    }
}
