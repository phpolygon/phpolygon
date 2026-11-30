<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Simulation;

use InvalidArgumentException;
use PHPolygon\Simulation\SupplyCircuit;
use PHPUnit\Framework\TestCase;

final class SupplyCircuitTest extends TestCase
{
    public function testDemandUpToTheCapacityIsSupplied(): void
    {
        $circuit = new SupplyCircuit(100.0);

        self::assertTrue($circuit->draw(100.0));
        self::assertSame(0, $circuit->trips());
    }

    public function testOverloadKeepsTheCircuitDownForTheOutage(): void
    {
        $circuit = new SupplyCircuit(100.0, outageTicks: 3);

        self::assertFalse($circuit->draw(101.0));
        self::assertSame(2, $circuit->remainingOutage());
        self::assertFalse($circuit->draw(0.0));
        self::assertFalse($circuit->draw(500.0));
        self::assertTrue($circuit->draw(50.0));
        self::assertSame(1, $circuit->trips());
    }

    public function testCircuitTripsAgainWhileTheDemandStaysTooHigh(): void
    {
        $circuit = new SupplyCircuit(100.0);

        $circuit->draw(101.0);
        $circuit->draw(101.0);

        self::assertSame(2, $circuit->trips());
    }

    public function testModulesRaiseTheCapacityUpToTheLimit(): void
    {
        $circuit = new SupplyCircuit(500.0, moduleCapacity: 200.0, maxModules: 2);

        self::assertTrue($circuit->addModule());
        self::assertTrue($circuit->addModule());
        self::assertFalse($circuit->canAddModule());
        self::assertFalse($circuit->addModule());
        self::assertSame(900.0, $circuit->capacity());
    }

    public function testAFaultTakesTheCircuitDownForExactlyItsTicks(): void
    {
        $circuit = new SupplyCircuit(100.0);

        $circuit->fail(2);

        self::assertFalse($circuit->draw(1.0));
        self::assertFalse($circuit->draw(1.0));
        self::assertTrue($circuit->draw(1.0));
        self::assertSame(1, $circuit->faults());
        self::assertSame(0, $circuit->trips());
    }

    public function testAFaultDoesNotShortenALongerOutage(): void
    {
        $circuit = new SupplyCircuit(100.0);
        $circuit->fail(5);

        $circuit->fail(2);

        self::assertSame(5, $circuit->remainingOutage());
    }

    public function testAFaultNeedsAtLeastOneTick(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SupplyCircuit(100.0))->fail(0);
    }

    public function testOnlyARunningOutageCanBeLockedOut(): void
    {
        $circuit = new SupplyCircuit(100.0);

        $circuit->lockOut();
        self::assertFalse($circuit->isLockedOut());

        $circuit->fail(2);
        $circuit->lockOut();
        self::assertTrue($circuit->isLockedOut());

        $circuit->draw(1.0);
        $circuit->draw(1.0);
        self::assertFalse($circuit->isLockedOut());

        $circuit->fail(1);
        self::assertFalse($circuit->isLockedOut());
    }

    public function testStateSurvivesSavingAndLoading(): void
    {
        $circuit = new SupplyCircuit(100.0, moduleCapacity: 50.0, maxModules: 1, outageTicks: 4);
        $circuit->addModule();
        $circuit->draw(200.0);
        $circuit->fail(7);
        $circuit->lockOut();

        $copy = new SupplyCircuit(100.0, moduleCapacity: 50.0, maxModules: 1, outageTicks: 4);
        $copy->restore($circuit->toArray());

        self::assertEquals($circuit, $copy);
    }

    public function testAnOutageNeedsAtLeastOneTick(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SupplyCircuit(100.0, outageTicks: 0);
    }
}
