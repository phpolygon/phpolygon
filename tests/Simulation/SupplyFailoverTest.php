<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Simulation;

use InvalidArgumentException;
use PHPolygon\Simulation\SupplyCircuit;
use PHPolygon\Simulation\SupplyFailover;
use PHPUnit\Framework\TestCase;

final class SupplyFailoverTest extends TestCase
{
    public function testWorkingCircuitsSupplyTheirOwnLoad(): void
    {
        $circuits = [new SupplyCircuit(100.0), new SupplyCircuit(100.0)];

        $outcome = SupplyFailover::draw($circuits, [60.0, 70.0]);

        self::assertSame([0 => 0, 1 => 1], $outcome->suppliers);
        self::assertSame([], $outcome->cascaded);
    }

    public function testAnotherCircuitTakesOverAFailedOne(): void
    {
        $circuits = [new SupplyCircuit(100.0), new SupplyCircuit(100.0)];
        $circuits[0]->fail(2);

        $first = SupplyFailover::draw($circuits, [40.0, 60.0]);
        $second = SupplyFailover::draw($circuits, [40.0, 60.0]);
        $third = SupplyFailover::draw($circuits, [40.0, 60.0]);

        self::assertSame([0 => 1, 1 => 1], $first->suppliers);
        self::assertSame([0 => 1, 1 => 1], $second->suppliers);
        self::assertSame([0 => 0, 1 => 1], $third->suppliers);
        self::assertSame(0, $circuits[1]->trips());
    }

    public function testTakingOverTooMuchBringsTheReceiverDownToo(): void
    {
        $circuits = [new SupplyCircuit(100.0), new SupplyCircuit(100.0, outageTicks: 3)];
        $circuits[0]->fail(1);

        $outcome = SupplyFailover::draw($circuits, [41.0, 60.0]);

        self::assertSame([0 => null, 1 => null], $outcome->suppliers);
        self::assertSame([1], $outcome->cascaded);
        self::assertSame(1, $circuits[1]->trips());
        self::assertSame(2, $circuits[1]->remainingOutage());
    }

    public function testNothingIsHandedOverAgainAfterACascade(): void
    {
        $circuits = [new SupplyCircuit(100.0), new SupplyCircuit(100.0, outageTicks: 2)];
        $circuits[0]->fail(4);
        $demands = [60.0, 60.0];

        SupplyFailover::draw($circuits, $demands);
        $second = SupplyFailover::draw($circuits, $demands);
        $third = SupplyFailover::draw($circuits, $demands);
        $fourth = SupplyFailover::draw($circuits, $demands);
        $fifth = SupplyFailover::draw($circuits, $demands);

        self::assertSame([0 => null, 1 => null], $second->suppliers);
        self::assertSame([0 => null, 1 => 1], $third->suppliers);
        self::assertSame([0 => null, 1 => 1], $fourth->suppliers);
        self::assertSame([0 => 0, 1 => 1], $fifth->suppliers);
        self::assertSame(1, $circuits[1]->trips());
    }

    public function testALaterOutageIsHandedOverAgain(): void
    {
        $circuits = [new SupplyCircuit(100.0), new SupplyCircuit(100.0, outageTicks: 2)];
        $circuits[0]->fail(1);
        SupplyFailover::draw($circuits, [60.0, 60.0]);
        SupplyFailover::draw($circuits, [60.0, 60.0]);
        $circuits[0]->fail(1);

        $outcome = SupplyFailover::draw($circuits, [30.0, 60.0]);

        self::assertSame([0 => 1, 1 => 1], $outcome->suppliers);
    }

    public function testAnOverloadedCircuitHandsItsLoadOver(): void
    {
        $circuits = [new SupplyCircuit(100.0), new SupplyCircuit(300.0)];

        $outcome = SupplyFailover::draw($circuits, [150.0, 60.0]);

        self::assertSame([0 => 1, 1 => 1], $outcome->suppliers);
        self::assertSame([], $outcome->cascaded);
        self::assertSame(1, $circuits[0]->trips());
    }

    public function testACircuitOverloadedByItsOwnLoadIsNotACascade(): void
    {
        $circuits = [new SupplyCircuit(100.0)];

        $outcome = SupplyFailover::draw($circuits, [101.0]);

        self::assertSame([0 => null], $outcome->suppliers);
        self::assertSame([], $outcome->cascaded);
    }

    public function testTheLoadGoesToTheCircuitWithTheMostSpareCapacity(): void
    {
        $circuits = [new SupplyCircuit(100.0), new SupplyCircuit(100.0), new SupplyCircuit(100.0)];
        $circuits[0]->fail(1);

        $outcome = SupplyFailover::draw($circuits, [30.0, 50.0, 20.0]);

        self::assertSame(2, $outcome->suppliers[0]);
        self::assertSame(1, $outcome->suppliers[1]);
    }

    public function testNothingSuppliesWhenEveryCircuitIsDown(): void
    {
        $circuits = [new SupplyCircuit(100.0), new SupplyCircuit(100.0)];
        $circuits[0]->fail(1);
        $circuits[1]->fail(2);

        $outcome = SupplyFailover::draw($circuits, [10.0, 10.0]);

        self::assertSame([0 => null, 1 => null], $outcome->suppliers);
        self::assertSame(0, $circuits[0]->remainingOutage());
        self::assertSame(1, $circuits[1]->remainingOutage());
    }

    public function testEveryCircuitNeedsADemand(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SupplyFailover::draw([new SupplyCircuit(100.0)], []);
    }
}
