<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPolygon\Transport\TransportCycle;
use PHPolygon\Transport\TransportEquipment;
use PHPolygon\Transport\TransportPhase;
use PHPolygon\Transport\TransportPlace;

final class TransportCycleTest extends TestCase
{
    /** @return iterable<string, array{TransportEquipment}> */
    public static function tiers(): iterable
    {
        yield 'manual' => [new TransportEquipment(capacity: 1, loadSeconds: 1.5, unloadSeconds: 1.0, speed: 1.0)];
        yield 'machine' => [new TransportEquipment(capacity: 3, loadSeconds: 0.5, unloadSeconds: 0.5, speed: 4.0, acceleration: 2.0)];
    }

    #[DataProvider('tiers')]
    public function testEveryItemIsAlwaysSomewhereAndAllArrive(TransportEquipment $equipment): void
    {
        $cycle = new TransportCycle(6.0, $equipment, 7);

        $delivered = 0;
        $phases = [];
        for ($t = 0.0; $t < 200.0; $t += 0.05) {
            $state = $cycle->state($t);
            self::assertSame(
                7,
                $state->atSource + $state->onCarrier + ($state->handling === null ? 0 : 1) + $state->delivered,
                "t = $t",
            );
            self::assertGreaterThanOrEqual($delivered, $state->delivered);
            self::assertGreaterThanOrEqual(0, $state->atSource);
            $delivered = $state->delivered;
            $phases[$state->phase->value] = true;
        }
        self::assertSame(7, $delivered);
        self::assertSame(['load', 'drive', 'unload', 'return', 'done'], array_keys($phases));
        self::assertTrue($cycle->sample(200.0)->finished);
        self::assertSame(0.0, $cycle->sample(200.0)->distance);
    }

    public function testTheLastTripCarriesTheRestAndLoadsOnlyThat(): void
    {
        $cycle = new TransportCycle(8.0, new TransportEquipment(3, 1.0, 1.0, 2.0), 7);

        self::assertSame(3, $cycle->tripCount());
        // A full trip: 3 s load, 4 s out, 3 s unload, 4 s back.
        self::assertEqualsWithDelta(28.0, $cycle->tripStart(2), 1e-9);
        self::assertSame(1, $cycle->state(28.0)->cargo);
        self::assertSame(TransportPhase::Load, $cycle->state(28.5)->phase);
        self::assertSame(TransportPhase::Drive, $cycle->state(29.0)->phase);
        self::assertEqualsWithDelta(38.0, $cycle->tripStart(3), 1e-9);
        self::assertSame(TransportPhase::Done, $cycle->state(38.0)->phase);
        self::assertEqualsWithDelta(48.0, $cycle->sample(38.0)->travel, 1e-9);
    }

    public function testItemsMoveOneAfterAnother(): void
    {
        $cycle = new TransportCycle(4.0, new TransportEquipment(3, 2.0, 1.0, 1.0));

        $state = $cycle->state(3.0);
        self::assertSame(1, $state->handling);
        self::assertEqualsWithDelta(0.5, $state->handlingProgress, 1e-9);
        self::assertSame(TransportPlace::Carrier, $state->placeOf(0));
        self::assertSame(TransportPlace::Loading, $state->placeOf(1));
        self::assertSame(TransportPlace::Source, $state->placeOf(2));
        self::assertSame(TransportPlace::None, $state->placeOf(3));
        self::assertNull($state->atSource);

        // 6 s loading, 4 s driving, then the second item is half way down.
        $state = $cycle->state(11.5);
        self::assertSame(TransportPhase::Unload, $state->phase);
        self::assertSame(TransportPlace::Destination, $state->placeOf(0));
        self::assertSame(TransportPlace::Unloading, $state->placeOf(1));
        self::assertSame(TransportPlace::Carrier, $state->placeOf(2));
        self::assertSame(1, $state->delivered);
    }

    public function testNothingToCarryIsDone(): void
    {
        $cycle = new TransportCycle(4.0, new TransportEquipment(2, 1.0, 1.0, 1.0), 0);

        self::assertSame(TransportPhase::Done, $cycle->state(0.0)->phase);
        self::assertTrue($cycle->sample(0.0)->finished);
    }

    public function testEquipmentRejectsNonsense(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TransportEquipment(0, 1.0, 1.0, 1.0);
    }
}
