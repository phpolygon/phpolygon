<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

/**
 * A {@see TransportCycle} at one moment. With a finite load
 * atSource + onCarrier + (1 while an item is handled) + delivered is that load.
 */
final class TransportState
{
    public function __construct(
        public readonly TransportPhase $phase,
        /** Trips completed before this one. */
        public readonly int $trip,
        /** Items this trip carries. */
        public readonly int $cargo,
        /** Items lying on the carrier (not counting one in the handler's grip). */
        public readonly int $onCarrier,
        /** Items put down at the destination by this trip. */
        public readonly int $unloaded,
        /** Items put down at the destination by all trips. */
        public readonly int $delivered,
        /** Items still at the source; null for an endless supply. */
        public readonly ?int $atSource,
        /** Cargo slot of the item being loaded or unloaded, or null. */
        public readonly ?int $handling,
        /** 0..1 of the way of the handled item. */
        public readonly float $handlingProgress,
    ) {
    }

    public function placeOf(int $slot): TransportPlace
    {
        if ($slot < 0 || $slot >= $this->cargo) {
            return TransportPlace::None;
        }

        return match ($this->phase) {
            TransportPhase::Load => match (true) {
                $slot === $this->handling => TransportPlace::Loading,
                $slot < $this->onCarrier => TransportPlace::Carrier,
                default => TransportPlace::Source,
            },
            TransportPhase::Drive => TransportPlace::Carrier,
            TransportPhase::Unload => match (true) {
                $slot === $this->handling => TransportPlace::Unloading,
                $slot < $this->unloaded => TransportPlace::Destination,
                default => TransportPlace::Carrier,
            },
            TransportPhase::Return => TransportPlace::Destination,
            TransportPhase::Done => TransportPlace::None,
        };
    }
}
