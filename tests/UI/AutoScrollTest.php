<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI;

use PHPolygon\UI\AutoScroll;
use PHPUnit\Framework\TestCase;

/**
 * A scroll region that moves on its own (credits, long notices) and gets out of
 * the way as soon as the player scrolls.
 */
final class AutoScrollTest extends TestCase
{
    public function testWaitsForTheStartDelayBeforeMoving(): void
    {
        $scroll = new AutoScroll(40.0, startDelay: 1.0);

        self::assertSame(0.0, $scroll->advance(0.5, 0.0, 500.0));
        self::assertSame(0.0, $scroll->advance(0.5, 0.0, 500.0));
        self::assertSame(20.0, $scroll->advance(0.5, 0.0, 500.0));
    }

    public function testStopsAtTheEnd(): void
    {
        $scroll = new AutoScroll(100.0, startDelay: 0.0);

        self::assertSame(30.0, $scroll->advance(1.0, 0.0, 30.0));
        self::assertSame(30.0, $scroll->advance(1.0, 30.0, 30.0));
    }

    public function testManualScrollingPausesAndContinuesFromThere(): void
    {
        $scroll = new AutoScroll(10.0, startDelay: 0.0, resumeDelay: 2.0);

        self::assertSame(10.0, $scroll->advance(1.0, 0.0, 500.0));
        // The player moved the region: keep their position, wait, then go on.
        self::assertSame(200.0, $scroll->advance(1.0, 200.0, 500.0));
        self::assertSame(200.0, $scroll->advance(1.0, 200.0, 500.0));
        self::assertSame(200.0, $scroll->advance(1.0, 200.0, 500.0));
        self::assertSame(210.0, $scroll->advance(1.0, 200.0, 500.0));
    }

    public function testStandsStillWhenAsked(): void
    {
        $scroll = new AutoScroll(40.0, startDelay: 0.0);

        self::assertSame(0.0, $scroll->advance(1.0, 0.0, 500.0, still: true));
        self::assertSame(75.0, $scroll->advance(1.0, 75.0, 500.0, still: true));
    }

    public function testResetStartsOver(): void
    {
        $scroll = new AutoScroll(40.0, startDelay: 1.0);
        $scroll->advance(2.0, 0.0, 500.0);

        $scroll->reset();

        self::assertSame(0.0, $scroll->advance(0.5, 0.0, 500.0));
    }
}
