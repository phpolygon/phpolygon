<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Simulation;

use PHPolygon\Simulation\GameClock;
use PHPUnit\Framework\TestCase;

final class GameClockTest extends TestCase
{
    public function testHourlyTicksRollOverIntoDays(): void
    {
        $clock = new GameClock(minutesPerTick: 60);

        self::assertSame(24, $clock->ticksPerDay());
        self::assertTrue($clock->isFirstTickOfDay());
        for ($i = 0; $i < 23; $i++) {
            $clock->step();
        }
        self::assertSame(23, $clock->hourOfDay());
        self::assertTrue($clock->isLastTickOfDay());

        $clock->step();
        self::assertSame(1, $clock->day());
        self::assertSame(0, $clock->hourOfDay());
        self::assertTrue($clock->isFirstTickOfDay());
    }

    public function testMinutesWithinTheDay(): void
    {
        $clock = new GameClock(minutesPerTick: 15);
        for ($i = 0; $i < 6; $i++) {
            $clock->step();
        }

        self::assertSame(90, $clock->minuteOfDay());
        self::assertSame(1, $clock->hourOfDay());
    }

    public function testAdvanceAccumulatesFractions(): void
    {
        $clock = new GameClock(ticksPerSecond: 1.0);
        $due = 0;
        for ($i = 0; $i < 10; $i++) {
            $due += $clock->advance(0.1);
        }

        self::assertSame(1, $due);
        self::assertSame(0, $clock->tick(), 'advance() only reports; the caller steps');
    }

    public function testSpeedScalesTheDueTicks(): void
    {
        $clock = new GameClock(ticksPerSecond: 2.0);
        $clock->setSpeed(5.0);

        self::assertSame(10, $clock->advance(1.0));
    }

    public function testPauseStopsTheClock(): void
    {
        $clock = new GameClock();
        $clock->pause();

        self::assertSame(0, $clock->advance(10.0));
        $clock->resume();
        self::assertSame(10, $clock->advance(10.0));
    }

    public function testLongFrameIsCappedAndTheRestDropped(): void
    {
        $clock = new GameClock(maxTicksPerAdvance: 5);

        self::assertSame(5, $clock->advance(100.0));
        self::assertSame(0, $clock->advance(0.5));
    }

    public function testStateRoundTrip(): void
    {
        $clock = new GameClock(minutesPerTick: 60);
        $clock->step();
        $clock->setSpeed(2.0);
        $clock->pause();

        $copy = new GameClock(minutesPerTick: 60);
        $copy->restore($clock->toArray());

        self::assertSame($clock->toArray(), $copy->toArray());
    }

    public function testRejectsTickLengthThatDoesNotDivideADay(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new GameClock(minutesPerTick: 7);
    }

    public function testRejectsZeroSpeed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new GameClock())->setSpeed(0.0);
    }
}
