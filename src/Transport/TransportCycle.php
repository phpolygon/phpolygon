<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

/**
 * Load, drive out, unload, drive back - as plain data over one clock. A trip is a
 * {@see RouteTimetable} there and back with the loading time as the dwell at the start and
 * the unloading time as the dwell at the end; the last trip of a finite load carries the
 * rest. Items are handled one after another, in the order of {@see CargoOrder}.
 */
final class TransportCycle implements MotionPlan
{
    private const float EPSILON = 1e-9;

    private readonly float $length;

    private readonly ?int $items;

    private readonly int $fullTrips;

    private readonly int $rest;

    private readonly RouteTimetable $full;

    private readonly ?RouteTimetable $last;

    /**
     * @param float $length metres from the source (route start) to the destination (route end)
     * @param int|null $items the whole load; null = endless supply
     */
    public function __construct(
        float $length,
        public readonly TransportEquipment $equipment,
        ?int $items = null,
        public readonly CargoOrder $order = CargoOrder::Stack,
    ) {
        $this->length = max(0.0, $length);
        $this->items = $items === null ? null : max(0, $items);
        $this->fullTrips = $this->items === null ? PHP_INT_MAX : intdiv($this->items, $equipment->capacity);
        $this->rest = $this->items === null ? 0 : $this->items % $equipment->capacity;
        $this->full = $this->timetable($equipment->capacity);
        $this->last = $this->rest > 0 ? $this->timetable($this->rest) : null;
    }

    public function maxSpeed(): float
    {
        return $this->equipment->speed;
    }

    /** Number of trips of a finite load, null for an endless one. */
    public function tripCount(): ?int
    {
        return $this->items === null ? null : $this->fullTrips + ($this->rest > 0 ? 1 : 0);
    }

    /** Trips completed at $clock. */
    public function tripAt(float $clock): int
    {
        $period = $this->full->period();
        if ($period <= 0.0) {
            return 0;
        }
        $clock = max(0.0, $clock) + self::EPSILON;
        $trip = (int) floor($clock / $period);
        if ($this->items === null || $trip < $this->fullTrips) {
            return $trip;
        }
        if ($this->last !== null && $clock < $this->fullTrips * $period + $this->last->period()) {
            return $this->fullTrips;
        }

        return (int) $this->tripCount();
    }

    /** Clock at which trip $trip (0-based) starts loading. */
    public function tripStart(int $trip): float
    {
        $full = min($trip, $this->fullTrips);
        $start = $full * $this->full->period();

        return $trip > $this->fullTrips && $this->last !== null ? $start + $this->last->period() : $start;
    }

    public function cargoOf(int $trip): int
    {
        if ($trip < $this->fullTrips) {
            return $this->equipment->capacity;
        }

        return $trip === $this->fullTrips ? $this->rest : 0;
    }

    /** Items delivered by the trips before $trip. */
    public function deliveredBefore(int $trip): int
    {
        $delivered = $trip * $this->equipment->capacity;

        return $this->items === null ? $delivered : min($this->items, $delivered);
    }

    /** Metres driven by the trips before $trip. */
    public function travelBefore(int $trip): float
    {
        return $trip * 2.0 * $this->length;
    }

    public function sample(float $clock): RouteSample
    {
        $trip = $this->tripAt($clock);
        $timetable = $this->timetableOf($trip);
        if ($timetable === null) {
            return new RouteSample(0.0, $this->travelBefore($trip), false, 0.0, 0.0, 0.0, finished: true);
        }
        $local = $timetable->sample(min(max(0.0, $clock - $this->tripStart($trip)), $timetable->period()));
        // The end of this trip is the start of the next: never wrap within one trip's timetable.
        return new RouteSample(
            $local->distance,
            $this->travelBefore($trip) + $local->travel,
            $local->forward,
            $local->speed,
            $local->toNextStop,
            $local->secondsToLegEnd,
            $local->stopIndex,
            $local->dwellProgress,
            $local->dwellLeft,
        );
    }

    public function state(float $clock): TransportState
    {
        $trip = $this->tripAt($clock);
        $sample = $this->sample($clock);
        $before = $this->deliveredBefore($trip);
        $cargo = $this->cargoOf($trip);
        $onCarrier = 0;
        $unloaded = 0;
        $handling = null;
        $progress = 0.0;

        if ($sample->finished || $cargo === 0) {
            $phase = TransportPhase::Done;
            $cargo = 0;
        } elseif ($sample->stopIndex !== null) {
            $done = $sample->dwellProgress * $cargo;
            $count = min($cargo - 1, (int) floor($done + self::EPSILON));
            $progress = max(0.0, min(1.0, $done - $count));
            if ($sample->stopIndex === 0) {
                $phase = TransportPhase::Load;
                $handling = $count;
                $onCarrier = $count;
            } else {
                $phase = TransportPhase::Unload;
                // $count items are down already; which slot goes next depends on the order.
                $handling = $this->order === CargoOrder::Stack ? $cargo - 1 - $count : $count;
                $unloaded = $count;
                $onCarrier = $cargo - $count - 1;
            }
        } elseif ($sample->forward) {
            $phase = TransportPhase::Drive;
            $onCarrier = $cargo;
        } else {
            $phase = TransportPhase::Return;
            $unloaded = $cargo;
        }

        $delivered = $before + $unloaded;
        $atSource = $this->items === null
            ? null
            : $this->items - $delivered - $onCarrier - ($handling === null ? 0 : 1);

        return new TransportState($phase, $trip, $cargo, $onCarrier, $unloaded, $delivered, $atSource, $handling, $progress, $this->order);
    }

    private function timetableOf(int $trip): ?RouteTimetable
    {
        if ($trip < $this->fullTrips) {
            return $this->full;
        }

        return $trip === $this->fullTrips ? $this->last : null;
    }

    private function timetable(int $cargo): RouteTimetable
    {
        return new RouteTimetable(
            $this->length,
            [
                [0.0, $cargo * $this->equipment->loadSeconds],
                [$this->length, $cargo * $this->equipment->unloadSeconds],
            ],
            $this->equipment->speed,
            $this->equipment->acceleration,
            RouteEnd::PingPong,
        );
    }
}
